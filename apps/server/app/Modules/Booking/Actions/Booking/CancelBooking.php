<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Booking;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Ui\Words;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Booking\Contracts\CallPresence;
use App\Modules\Booking\Contracts\OwnMoney;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Enums\QueueStatus;
use App\Modules\Booking\Enums\RefundReason;
use App\Modules\Booking\Events\BookingCancelled;
use App\Modules\Booking\Events\UnpaidBookingEnded;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\BookingNotices;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\CancelBy;
use App\Modules\Booking\Support\LineEnd;
use App\Modules\Booking\Support\OpenOffer;
use App\Modules\Booking\Support\PatientLine;
use App\Modules\Booking\Support\RefundRule;
use App\Modules\Booking\Support\RefundShare;
use App\Modules\Booking\Support\TimesOfBooking;
use App\Modules\Calls\Actions\MoveConsult;
use App\Modules\DoctorPortal\Support\Intervention;
use App\Modules\Doctors\Support\CannotCome;
use App\Modules\Doctors\Support\SlotDesk;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Ends a booking before its start: login, slot, booking, consult, in this order (plan-WP-12 decisions 29 and 30). The login is
 * asked because money goes back: one that was locked or signed out meanwhile decides nothing. The system has none.
 *
 * What is owed back is worked out here, under the locks, from the rules stored on the booking, and written in the same
 * transaction as the cancel: a paid booking is never cancelled without it, and a debt is decided once. The share the page showed is
 * only compared: less than that is refused, more is given (the doctor went on leave a minute ago). An unpaid booking owes nothing;
 * a payment that comes for it later is ConfirmBooking's.
 *
 * The same login that cancels twice (a double press, an answer that was lost) gets the cancelled booking again and nothing is
 * written.
 *
 * An instant consult has no time and no slot. PatientLine ends it with the locks of the line; what may be done and what goes back is
 * asked here, by the same questions.
 */
final class CancelBooking
{
    public function __construct(
        private readonly BookingAccess $access,
        private readonly OwnMoney $ownMoney,
        private readonly PersonAccess $people,
        private readonly StillSignedIn $signedIn,
        private readonly SlotDesk $slots,
        private readonly TimesOfBooking $bookingTimes,
        private readonly OpenOffer $offers,
        private readonly CannotCome $cannotCome,
        private readonly MoveConsult $moveConsult,
        private readonly PatientLine $line,
        private readonly CallPresence $presence,
        private readonly SettingsService $settings,
        private readonly BookingNotices $notices,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  string  $bookingId  the caller has asked who may
     * @return Booking as it is now: cancelled. It refuses with a BookingProblem: share_changed, too_late_to_cancel,
     *                 not_open_any_more, own_money (409)
     *
     * @throws AuthenticationException the login was locked or signed out
     * @throws StaleWrite the page is older than the booking
     * @throws ValidationException a place for the money was named that nobody was asked for
     */
    public function handle(string $bookingId, CancelBy $by): Booking
    {
        // A booking never gets or loses its slot column by itself, so this one read needs no lock.
        if (Booking::query()->findOrFail($bookingId, ['id', 'slot_id'])->slot_id === null) {
            return $this->leaveLine($bookingId, $by);
        }
        DB::transaction(function () use ($bookingId, $by): void {
            if ($by->user !== null) {
                $this->signedIn->assert($by->user->id);
            }
            $seen = Booking::query()->findOrFail($bookingId, ['id', 'slot_id']);
            $offered = $this->bookingTimes->lock($bookingId, [$seen->slot_id ?? throw new LogicException("booking {$bookingId} lost its time")]);
            $booking = Booking::query()->whereKey($bookingId)->lockForUpdate()->firstOrFail();
            $this->assertMay($by, $booking);
            if ($this->isDoneAlready($by, $booking)) {
                return;
            }
            if ($this->isPaidMeanwhile($by, $booking)) {
                throw BookingProblem::alreadyPaid();
            }
            if ($by->version !== null) {
                ETag::check('bookings', $booking->id, $by->version);
            }
            // Moved between the two reads: the lock is on the time it has left. No version is that old, and the system looks again.
            if ($booking->slot_id !== $seen->slot_id) {
                throw new BookingProblem('not_open_any_more');
            }
            // The answer of the patient's side, or nobody's: the offer of another doctor ends with the booking.
            $this->offers->end($booking, $by->reason === RefundReason::PatientCancel ? Intervention::DECLINED : Intervention::LAPSED, $by->user, $offered);
            $this->end($booking, $by);
        }, 3);

        return Booking::query()->findOrFail($bookingId);
    }

    /** The patient leaves the line, before a doctor or after a yes; or the office ends it. Once the call runs, it is ended there. */
    private function leaveLine(string $bookingId, CancelBy $by): Booking
    {
        $this->line->end($bookingId, function (Booking $booking, ?QueueEntry $entry) use ($by): ?LineEnd {
            $this->assertMay($by, $booking);
            if ($this->isDoneAlready($by, $booking)) {
                return null;
            }
            $status = BookingStatus::from($booking->status);
            $isPaid = in_array($status, [BookingStatus::InQueue, BookingStatus::Assigned], true);
            if ($by->reason === RefundReason::PatientCancel && $by->shareShown === null && $isPaid) {
                throw BookingProblem::alreadyPaid();
            }
            if ($by->version !== null) {
                ETag::check('bookings', $booking->id, $by->version);
            }
            if (! $isPaid && $status !== BookingStatus::PendingPayment) {
                throw new BookingProblem('not_open_any_more');
            }
            $owed = $this->owed($booking, $by, $isPaid ? RefundRule::leavesQueue($booking, $entry, $this->clock->now(), $this->presence->of($booking->id)) : null);

            return new LineEnd(BookingStatus::Cancelled, QueueStatus::Left, ($owed->reason ?? $by->reason)->value, $owed, $by->user, $by->words,
                $this->refundTo($booking, $by, $owed), $isPaid ? BookingNotices::QUEUE_ENDED : null);
        }, fn () => $by->user === null ? null : $this->signedIn->assert($by->user->id));

        return Booking::query()->findOrFail($bookingId);
    }

    /** The patient's side is asked again under the locks: a right that ended a moment ago cancels nothing. */
    private function assertMay(CancelBy $by, Booking $booking): void
    {
        if ($by->reason === RefundReason::PatientCancel) {
            $user = $by->user ?? throw new LogicException('the patient\'s side has a login');
            $this->people->forget();
            $this->access->side($user, $booking->person_id);
            $this->access->find($user, $booking->person_id, $booking->id);
        }
    }

    private function isDoneAlready(CancelBy $by, Booking $booking): bool
    {
        return $by->user !== null && $booking->status === BookingStatus::Cancelled->value && $booking->cancelled_by === $by->user->id;
    }

    /**
     * "Let this time go" that crossed a payment: the page knew of none, so its version is old as well. "Something has changed" would be
     * true and would not say what, so this answer comes before the version is compared. Both refuse. From the start of the consult on,
     * and for a request that names no version at all, the order is as for everybody else.
     */
    private function isPaidMeanwhile(CancelBy $by, Booking $booking): bool
    {
        return $by->reason === RefundReason::PatientCancel && $by->shareShown === null && ! $by->giveAll && ($by->version ?? '') !== ''
            && $booking->status === BookingStatus::Confirmed->value && ! $this->hasBegun($booking);
    }

    private function hasBegun(Booking $booking): bool
    {
        return $booking->scheduled_start === null || $this->clock->now()->greaterThanOrEqualTo($booking->scheduled_start);
    }

    private function end(Booking $booking, CancelBy $by): void
    {
        $status = BookingStatus::from($booking->status);
        $isPaid = $status === BookingStatus::Confirmed;
        $doctorCannotCome = $isPaid && $this->cannotCome->is((string) $booking->slot_id);
        $this->assertOpen($booking, $by, $status, $doctorCannotCome);
        $rule = $isPaid ? RefundRule::patientCancels($booking, $booking->moves()->get(), $this->clock->now(), $doctorCannotCome) : null;
        $owed = $this->owed($booking, $by, $rule);
        $refundTo = $this->refundTo($booking, $by, $owed);
        $now = $this->clock->now();

        $after = [
            'cancelled_at' => $now, 'cancelled_by' => $by->user?->id, 'cancel_reason' => $by->words,
            ...($owed === null ? [] : [
                'refund_bp' => $owed->bp, 'refund_reason' => $owed->reason->value, 'refund_decided_at' => $now, 'refund_to' => $refundTo,
            ]),
        ];
        $booking->forceFill($after)->transitionTo(BookingStatus::Cancelled, ($owed->reason ?? $by->reason)->value, $by->user);
        $this->slots->free((string) $booking->slot_id);
        $this->moveConsult->handle($booking->id, 'cancelled');
        $this->audit->audit('booking.cancelled', $booking, ['status' => $status->value], ['status' => $booking->status, ...$after]);

        if ($isPaid) {
            $isByTheDoctor = $by->reason === RefundReason::DoctorUnavailable && $by->user !== null;
            $this->notices->patient($booking, $isByTheDoctor ? BookingNotices::OUT_CANCELLED : BookingNotices::CANCELLED);
            $this->notices->doctor($booking, BookingNotices::FOR_DOCTOR_CANCELLED);
            DB::afterCommit(static fn () => BookingCancelled::dispatch($booking->id));
        } else {
            DB::afterCommit(static fn () => UnpaidBookingEnded::dispatch($booking->id));
        }
    }

    /**
     * The side cancels until the start (decision 30), the office also after it. The system ends only what decision 31 leaves to it:
     * the consult should begin, the patient was told, and the doctor still cannot come. The doctor's side cancels until the start, once
     * the time is out of the calendar (plan-WP-19 decision 15).
     */
    private function assertOpen(Booking $booking, CancelBy $by, BookingStatus $status, bool $doctorCannotCome): void
    {
        $hasBegun = $this->hasBegun($booking);
        $isOpen = match ($by->reason) {
            RefundReason::DoctorUnavailable => $doctorCannotCome && ($by->user !== null ? ! $hasBegun : $hasBegun && $booking->doctor_out_since !== null),
            default => in_array($status, [BookingStatus::PendingPayment, BookingStatus::Confirmed], true),
        };
        if (! $isOpen) {
            throw new BookingProblem('not_open_any_more');
        }
        if ($hasBegun && $by->reason === RefundReason::PatientCancel) {
            throw new BookingProblem('too_late_to_cancel');
        }
    }

    /**
     * What goes back, and why. Null: nothing was paid, so nothing is written.
     *
     * @param  RefundShare|null  $rule  what the rule gives the patient now; null: the booking is not paid
     */
    private function owed(Booking $booking, CancelBy $by, ?RefundShare $rule): ?RefundShare
    {
        if (! $by->giveAll && $by->shareShown === null && $rule !== null) {
            throw BookingProblem::alreadyPaid();
        }
        if (! $by->giveAll && $by->shareShown !== null && ($rule === null || $rule->bp < $by->shareShown)) {
            throw new BookingProblem('share_changed');
        }
        if ($rule === null || $booking->fee_taka === 0) {
            return null;
        }

        // More than the rule is a gift of the office, and nobody makes one to their own side (plan-WP-13 decision 44).
        if ($by->giveAll && $by->user !== null && $rule->bp < RefundShare::ALL && $this->ownMoney->isOwn($by->user, $booking->id)) {
            throw new BookingProblem('own_money');
        }

        return match ($by->reason) {
            RefundReason::PatientCancel => $rule,
            default => new RefundShare($by->giveAll ? RefundShare::ALL : $rule->bp, $by->reason),
        };
    }

    /** The answer to "card or bKash, or the wallet?", which the page asks only when something comes back and the setting allows it. */
    private function refundTo(Booking $booking, CancelBy $by, ?RefundShare $owed): ?string
    {
        if ($by->refundTo !== null && (($owed?->taka($booking) ?? 0) === 0 || $this->settings->enum('refunds.destination') !== 'patient_choice')) {
            throw ValidationException::withMessages(['refund_to' => Words::get('booking_mine.cancel.refund_to_not_asked')]);
        }

        return $by->refundTo;
    }
}
