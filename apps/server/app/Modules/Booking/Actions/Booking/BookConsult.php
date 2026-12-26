<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Booking;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Support\BookablePerson;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Admin\Actions\CheckCoverage;
use App\Modules\Booking\Contracts\PaymentDoor;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\BookingStatusHistory;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\BookingKindRule;
use App\Modules\Booking\Support\BookingLabel;
use App\Modules\Booking\Support\BookingNumber;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\DangerGate;
use App\Modules\Booking\Support\PaidBy;
use App\Modules\Booking\Support\RuleSnapshot;
use App\Modules\Booking\Support\TimeOrder;
use App\Modules\Booking\Support\UpcomingBookings;
use App\Modules\Calls\Actions\OpenConsult;
use App\Modules\Doctors\Contracts\SlotOffer;
use App\Modules\Doctors\Support\SlotDesk;
use App\Modules\Payments\Contracts\FeeLookup;
use App\Modules\Payments\Contracts\FeeQuote;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Books one time for one person and holds it until it is paid (plan-WP-12 decisions 13 to 20). One transaction, and everything
 * the pages asked before is asked again in it, under the locks, in the order of the module README:
 *
 *   1. the person (PersonGuard::hold): two logins that book for one person at one moment stand in a row, so the question about
 *      a clash of times is true to the commit; an accepted deletion or a removal from the family comes before or after us;
 *   2. the login (StillSignedIn): the count of unpaid bookings of one login is true to the commit;
 *   3. the slot (SlotDesk::hold): one UPDATE, so of two patients who want it one gets it.
 *
 * What is refused leaves nothing behind: the hold is rolled back with the rest. A price of 0 has no payment, so the booking is
 * confirmed here, in the same transaction.
 */
final class BookConsult
{
    /** Read in one statement once both locks are held; what the slot decides is read after the hold. */
    private const array SETTINGS = [...DangerGate::SETTINGS, ...SlotDesk::SETTINGS, 'booking.max_unpaid', 'booking.max_lapsed_per_day', 'booking.hold_minutes'];

    public function __construct(
        private readonly PersonGuard $guard,
        private readonly BookingAccess $access,
        private readonly StillSignedIn $signedIn,
        private readonly BookablePerson $bookable,
        private readonly ConsentStatus $consent,
        private readonly CheckCoverage $coverage,
        private readonly DangerGate $danger,
        private readonly UpcomingBookings $upcoming,
        private readonly SlotDesk $slots,
        private readonly FeeLookup $fees,
        private readonly PaymentDoor $payments,
        private readonly SettingsService $settings,
        private readonly BookingNumber $numbers,
        private readonly OpenConsult $openConsult,
        private readonly ConfirmBooking $confirm,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @throws BookingProblem payments_not_open, consent_due, too_many_unpaid, time_clash, slot_taken, price_changed (409);
     *                        outside_coverage, danger_check_due (422)
     * @throws NotFoundHttpException this login does not act for the person
     */
    public function handle(User $booker, string $personId, TimeOrder $order): Booking
    {
        BookingKindRule::assertMayBeSold($order->kind, $order->proof);
        if (! $this->payments->isOpen()) {
            throw new BookingProblem('payments_not_open');
        }

        $bookingId = DB::transaction(function () use ($booker, $personId, $order): string {
            $person = $this->guard->hold($personId);
            $basis = $this->access->side($booker, $personId);
            $this->signedIn->assert($booker->id);
            // Both locks are ours: nothing is waited for between here and the hold.
            $this->settings->readAhead(self::SETTINGS);
            if (! $this->bookable->is($personId)) {
                throw new NotFoundHttpException;
            }
            if (! $this->consent->isCurrentFor($personId)) {
                throw new BookingProblem('consent_due');
            }
            $upazilaId = $person->upazila_id;
            if ($upazilaId === null || ! $this->coverage->covers($upazilaId)) {
                throw new BookingProblem('outside_coverage', 422, 'area');
            }
            $danger = $this->danger->pass($personId, $booker->id, $order->dangerCheckId);
            $this->assertNotTooMany($booker);
            // Before the hold: whoever taps twice hears of the clash, not "somebody took it".
            if ($this->upcoming->clashes($personId, $order->slotId)) {
                throw BookingProblem::timeClash($basis, $person->display_name);
            }

            $now = $this->clock->now();
            $payBy = $now->addMinutes($this->settings->int('booking.hold_minutes'));
            $slot = $this->slots->hold($order->slotId, $order->mode, $payBy, $payBy) ?? throw new BookingProblem('slot_taken', field: 'slot');
            // After the hold, which may have waited for somebody else.
            $this->settings->readAhead([...RuleSnapshot::SETTINGS, ...OpenConsult::SETTINGS], SettingScope::lookup(speciality: $slot->specialityId));
            $quote = $this->fees->for($slot->doctorId, $slot->specialityId, BookingKindRule::feeKind($order->kind), $order->mode, $now);
            if ($quote === null || $quote->feeTaka !== $order->feeShownTaka) {
                throw new BookingProblem('price_changed', field: 'fee', facts: ['fee_taka' => $quote?->feeTaka]);
            }

            $booking = $this->write($booker, $basis, $personId, $upazilaId, $order, $slot, $quote, $danger, $payBy);
            if ($booking->fee_taka === 0) {
                $this->confirm->handle($booking->id, PaidBy::free(), $booker);
            }

            return $booking->id;
        }, 3);

        return Booking::query()->findOrFail($bookingId);
    }

    /** The count holds to the commit: StillSignedIn has written the row of this login. */
    private function assertNotTooMany(User $booker): void
    {
        $most = $this->settings->int('booking.max_unpaid');
        if ($this->upcoming->unpaidOf($booker->id) >= $most) {
            throw new BookingProblem('too_many_unpaid', field: 'unpaid', facts: ['reason' => 'unpaid', 'limit' => $most]);
        }
        $most = $this->settings->int('booking.max_lapsed_per_day');
        $again = $this->upcoming->mayHoldAgainAt($booker->id, $most);
        if ($again !== null) {
            throw BookingProblem::tooManyLetGo($most, $again, (string) $this->settings->get('brand.support_phone'));
        }
    }

    private function write(User $booker, PersonBasis $basis, string $personId, string $upazilaId, TimeOrder $order, SlotOffer $slot, FeeQuote $quote, string $danger, CarbonImmutable $payBy): Booking
    {
        $now = $this->clock->now();
        $booking = Booking::query()->create([
            'number' => $this->numbers->next(),
            'person_id' => $personId,
            'booked_by_user_id' => $booker->id,
            'acting_for' => $basis !== PersonBasis::Own,
            'assisted_by_user_id' => $order->assist?->healthWorkerUserId,
            'kind' => $order->kind->value,
            'critical_alert_id' => $order->proof?->criticalAlertId,
            'parent_consult_id' => $order->proof?->parentConsultId,
            'mode' => $order->mode,
            'label' => BookingLabel::for($personId, $slot->doctorId),
            'speciality_id' => $slot->specialityId,
            'doctor_id' => $slot->doctorId,
            'slot_id' => $slot->slotId,
            'scheduled_start' => $slot->startsAt,
            'status' => BookingStatus::PendingPayment->value,
            'pay_by' => $payBy,
            'fee_taka' => $quote->feeTaka,
            'fee_schedule_id' => $quote->feeScheduleId,
            'platform_fee_bp' => $quote->platformFeeBp,
            'rules' => RuleSnapshot::now($this->settings, $slot->specialityId)->toArray(),
            'danger_check_id' => $danger === DangerGate::CLEAR ? $order->dangerCheckId : null,
            'upazila_id' => $upazilaId,
        ]);
        BookingStatusHistory::query()->create([
            'booking_id' => $booking->id, 'from_status' => null, 'to_status' => $booking->status, 'changed_by' => $booker->id, 'reason' => null, 'changed_at' => $now,
        ]);
        // Asks for the consent once more, on purpose: the hold may have waited, and a text published meanwhile makes it due.
        $this->openConsult->handle($booking->id, $personId, $slot->doctorId, $slot->specialityId, $order->kind->value, $order->mode, $booking->label,
            $order->assist?->healthWorkerUserId);
        $this->audit->audit('booking.created', $booking, after: [
            'number' => $booking->number, 'kind' => $booking->kind, 'mode' => $booking->mode, 'doctor_id' => $booking->doctor_id, 'slot_id' => $booking->slot_id,
            'scheduled_start' => $booking->scheduled_start, 'fee_taka' => $booking->fee_taka, 'acting_for' => $booking->acting_for, 'danger_check' => $danger,
        ]);

        return $booking;
    }
}
