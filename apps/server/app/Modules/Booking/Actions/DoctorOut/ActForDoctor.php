<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\DoctorOut;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Enums\BookingKind;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Policies\BookingPolicy;
use App\Modules\Booking\Support\BookingKindRule;
use App\Modules\Booking\Support\BookingNotices;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\CancelBy;
use App\Modules\Booking\Support\DoctorOutOrder;
use App\Modules\Booking\Support\MoveByDoctor;
use App\Modules\Booking\Support\NotTheirDoctor;
use App\Modules\Booking\Support\TimesOfBooking;
use App\Modules\Booking\Support\UpcomingBookings;
use App\Modules\Calls\Actions\HoldConsult;
use App\Modules\DoctorPortal\Support\Intervention;
use App\Modules\DoctorPortal\Support\Interventions;
use App\Modules\DoctorPortal\Support\NewIntervention;
use App\Modules\Doctors\Actions\Schedule\TakeTimeOut;
use App\Modules\Doctors\Contracts\SlotOffer;
use App\Modules\Doctors\Support\BookedWith;
use App\Modules\Doctors\Support\CalendarLock;
use App\Modules\Doctors\Support\SlotDesk;
use App\Modules\Payments\Contracts\FeeLookup;
use App\Modules\Payments\Contracts\PassMoney;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Support\Actions\Tasks\OpenCareCall;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The doctor cannot come (plan-WP-19 decisions 12 to 19): the consult is cancelled, given to another doctor who is free at the same time, or
 * taken to another time. The doctor does it, or the supervisor of a running shift or the office for them, always with a reason.
 *
 * One transaction, in the order of the module README with one lock put in: the person, the login, THE CALENDAR of the doctor, the times by
 * their ids, the booking. Then, always in this order: the task for the office, the leave for this time (so it is not sold again), the row
 * of what was done, and the change of the booking. Whatever is refused leaves nothing behind.
 *
 * A dearer doctor moves nothing: the time is held, and AnswerPass does the rest when the patient says yes.
 *
 * @phpstan-type Facts array{id: string, bookingId: string, doctorId: string, action: string, reason: string, actedBy: string, onceKey: string, supportTaskId: string, oldStart: CarbonImmutable}
 */
final class ActForDoctor
{
    /** Longer ago than this a doctor's bad month is over. */
    private const int OFTEN_DAYS = 30;

    public function __construct(
        private readonly PersonGuard $guard,
        private readonly StillSignedIn $signedIn,
        private readonly BookingPolicy $policy,
        private readonly Interventions $interventions,
        private readonly TimesOfBooking $bookingTimes,
        private readonly BookedWith $times,
        private readonly HoldConsult $consult,
        private readonly OpenCareCall $careCall,
        private readonly TakeTimeOut $takeOut,
        private readonly SlotDesk $slots,
        private readonly NotTheirDoctor $notTheirs,
        private readonly UpcomingBookings $upcoming,
        private readonly FeeLookup $fees,
        private readonly PassMoney $money,
        private readonly CancelBooking $cancel,
        private readonly MoveByDoctor $move,
        private readonly BookingNotices $notices,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @return Intervention what was done; for the second tap with one key what the first one did
     *
     * @throws BookingProblem by_the_hour, not_open_any_more, too_late_for_doctor, offer_open, slot_taken, patient_busy, price_changed, tap_used (409)
     * @throws PaymentProblem by_the_hour, share_released, due_in_basket (409): the money of this consult cannot go to another doctor (now)
     * @throws StaleWrite the page is older than the booking
     * @throws NotFoundHttpException no such booking, or not one this login may act for
     */
    public function handle(User $by, string $bookingId, DoctorOutOrder $order): Intervention
    {
        $id = DB::transaction(function () use ($by, $bookingId, $order): string {
            $seen = (Str::isUuid($bookingId) ? Booking::query()->find($bookingId, ['id', 'person_id', 'booked_by_user_id', 'doctor_id', 'slot_id', 'kind']) : null) ?? throw new NotFoundHttpException;
            $this->guard->hold($seen->person_id);
            // From here on the taps of one login stand in a row, so the question below is true to the commit.
            $this->signedIn->assert($by->id);
            $done = $this->interventions->ofTap($by->id, $order->onceKey);
            if ($done !== null) {
                return $done->bookingId === $seen->id && $done->action === $order->action ? $done->id : throw new BookingProblem('tap_used');
            }
            $this->assertMay($by, $seen);
            // A doctor now is paid by the hour and has no time in a calendar: the patient goes back into the line (WP-12b).
            if ($seen->kind === BookingKind::Instant->value) {
                throw new BookingProblem('by_the_hour');
            }
            if ($seen->slot_id === null || $seen->doctor_id === null) {
                throw new BookingProblem('not_open_any_more');
            }
            CalendarLock::take($seen->doctor_id);
            if ($order->slotId !== null && $this->times->ends([$order->slotId]) === []) {
                throw new BookingProblem('slot_taken', field: 'slot');
            }
            $this->bookingTimes->lock($seen->id, [$seen->slot_id, $order->slotId]);
            $booking = Booking::query()->whereKey($seen->id)->lockForUpdate()->firstOrFail();
            // Given to another doctor between the two reads: it is not theirs any more, and they learn no more than that.
            $this->assertMay($by, $booking);
            $this->assertOpen($booking, $seen, $order);
            ETag::check('bookings', $booking->id, $order->version);

            return $this->act($by, $booking, $order)->id;
        }, 3);

        return $this->interventions->find($id) ?? throw new LogicException("intervention {$id} is gone");
    }

    private function assertMay(User $by, Booking $booking): void
    {
        if (! $this->policy->actForDoctor($by, $booking)->allowed()) {
            throw new NotFoundHttpException;
        }
    }

    /** Only a paid consult that has not begun. After its start it is a no-show or a broken call, and both have their own rules. */
    private function assertOpen(Booking $booking, Booking $seen, DoctorOutOrder $order): void
    {
        if ($booking->status !== BookingStatus::Confirmed->value || $booking->slot_id !== $seen->slot_id || $booking->doctor_id !== $seen->doctor_id) {
            throw new BookingProblem('not_open_any_more');
        }
        if ($booking->scheduled_start === null || $this->clock->now()->greaterThanOrEqualTo($booking->scheduled_start)
            || $this->consult->handle($booking->id) !== 'waiting') {
            throw new BookingProblem('too_late_for_doctor');
        }
        // One question to the patient at a time. A cancel ends the open one.
        if ($order->action !== DoctorOutOrder::CANCEL && $this->interventions->pendingOf($booking->id) !== null) {
            throw new BookingProblem('offer_open');
        }
    }

    private function act(User $by, Booking $booking, DoctorOutOrder $order): Intervention
    {
        $id = (string) Str::uuid7();
        $facts = [
            'id' => $id, 'bookingId' => $booking->id, 'doctorId' => (string) $booking->doctor_id, 'action' => $order->action, 'reason' => $order->reason,
            'actedBy' => $by->id, 'onceKey' => $order->onceKey, 'oldStart' => $booking->scheduled_start ?? throw new LogicException('asked before'),
            'supportTaskId' => $this->careCall->handle($id, $booking->person_id, $booking->id),
        ];
        $this->takeOut->handle((string) $booking->slot_id, $by);
        // The words of the reason stay in the row: they may say why the doctor is ill.
        $this->audit->audit('booking.doctor_acted', $booking, [], ['intervention_id' => $id, 'action' => $order->action, 'for_the_doctor' => $by->account_kind === 'staff']);

        $done = match ($order->action) {
            DoctorOutOrder::CANCEL => $this->cancel($by, $booking, $facts),
            DoctorOutOrder::PASS => $this->pass($by, $booking, $order, $facts),
            default => $this->reschedule($by, $booking, $order, $facts),
        };
        $this->tellOfficeIfOften($booking, $done);

        return $done;
    }

    /** @param  Facts  $facts */
    private function cancel(User $by, Booking $booking, array $facts): Intervention
    {
        $done = $this->interventions->write(new NewIntervention(...$facts));
        $this->cancel->handle($booking->id, CancelBy::doctor($by));

        return $done;
    }

    /** @param  Facts  $facts */
    private function reschedule(User $by, Booking $booking, DoctorOutOrder $order, array $facts): Intervention
    {
        $now = $this->clock->now();
        $offer = $this->hold($booking, $order, $now->addMinutes($this->settings->int('booking.hold_minutes')));
        if ($offer->doctorId !== $booking->doctor_id) {
            throw new BookingProblem('slot_taken', field: 'slot');
        }
        $done = $this->interventions->write(new NewIntervention(...$facts, newStart: $offer->startsAt, newSlotId: $offer->slotId));
        $this->move->handle($booking, $done, $by);

        return $done;
    }

    /** @param  Facts  $facts */
    private function pass(User $by, Booking $booking, DoctorOutOrder $order, array $facts): Intervention
    {
        $start = $booking->scheduled_start ?? throw new LogicException('asked before');
        $until = min($this->clock->now()->addMinutes($this->settings->int('pass.decision_minutes')), $start);
        $offer = $this->hold($booking, $order, $until);
        $this->assertMayTake($by, $booking, $offer);
        $now = $this->clock->now();
        $quote = $this->fees->for($offer->doctorId, $offer->specialityId, BookingKindRule::feeKind(BookingKind::from($booking->kind)), $booking->mode, $now);
        if ($quote === null || $quote->feeTaka !== $order->feeShownTaka) {
            throw new BookingProblem('price_changed', field: 'fee', facts: ['fee_taka' => $quote?->feeTaka]);
        }

        $isDearer = $quote->feeTaka > $booking->fee_taka;
        $done = $this->interventions->write(new NewIntervention(...$facts, newStart: $offer->startsAt, newDoctorId: $offer->doctorId, newSlotId: $offer->slotId,
            oldFeeTaka: $booking->fee_taka, newFeeTaka: $quote->feeTaka, decisionDueAt: $isDearer ? $until : null));
        if ($isDearer) {
            // Asked now and not only when the patient pays: nobody gets an offer that the money refuses.
            $whyNot = $this->money->offer($done->id, $by)['why_not'];
            if ($whyNot !== null) {
                throw new PaymentProblem($whyNot);
            }
            $this->notices->patient($booking, BookingNotices::OUT_OFFER);

            return $done;
        }
        $this->move->handle($booking, $done, $by);
        // At the same price too: nothing goes back then, but the share of the first doctor becomes that of the second.
        $this->money->credit($done->id);

        return $done;
    }

    /** One UPDATE that asks everything a sale asks. The new time may be longer than the old one, so the person's other consults are asked too. */
    private function hold(Booking $booking, DoctorOutOrder $order, CarbonImmutable $until): SlotOffer
    {
        $offer = $this->slots->hold((string) $order->slotId, $booking->mode === 'audio' ? 'audio' : 'video', $until, $this->clock->now());
        if ($offer === null || $offer->specialityId !== $booking->speciality_id) {
            throw new BookingProblem('slot_taken', field: 'slot');
        }
        // Nobody is told of the other consult: a doctor hears only that this time does not do.
        if ($this->upcoming->clashes($booking->person_id, $offer->slotId, $booking->id)) {
            throw new BookingProblem('patient_busy', field: 'slot');
        }

        return $offer;
    }

    /** The same moment with another doctor, who is neither whoever acts here nor on the side of the patient (FR-DPT-09, RT-26, decision 16). */
    private function assertMayTake(User $by, Booking $booking, SlotOffer $offer): void
    {
        $isOther = $offer->doctorId !== $booking->doctor_id && $booking->scheduled_start !== null && $offer->startsAt->equalTo($booking->scheduled_start);
        $isActor = DB::table('doctors')->where('id', $offer->doctorId)->where('user_id', $by->id)->exists();
        if (! $isOther || $isActor || $this->notTheirs->of($booking, [$offer->doctorId]) !== []) {
            throw new BookingProblem('slot_taken', field: 'slot');
        }
    }

    /** Nobody is blocked; the office looks at it (Default 3). */
    private function tellOfficeIfOften(Booking $booking, Intervention $done): void
    {
        $times = $this->interventions->countSince($done->doctorId, $this->clock->now()->subDays(self::OFTEN_DAYS));
        if ($times > $this->settings->int('doctor_emergency.tell_office_after')) {
            $this->notices->officeAboutDoctor($booking, $done->doctorId);
        }
    }
}
