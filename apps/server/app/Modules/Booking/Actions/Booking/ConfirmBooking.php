<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Booking;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\BookablePerson;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Enums\ConfirmAnswer;
use App\Modules\Booking\Enums\RefundReason;
use App\Modules\Booking\Events\BookingConfirmed;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookedReferral;
use App\Modules\Booking\Support\BookingNotices;
use App\Modules\Booking\Support\DoctorOfOwnSide;
use App\Modules\Booking\Support\JoinLine;
use App\Modules\Booking\Support\PaidBy;
use App\Modules\Booking\Support\RefundShare;
use App\Modules\Booking\Support\UpcomingBookings;
use App\Modules\Calls\Actions\MoveConsult;
use App\Modules\Doctors\Enums\SlotStatus;
use App\Modules\Doctors\Support\SlotDesk;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * The only door to "confirmed" (plan-WP-12 decision 22). Whoever learns that a booking is paid calls it, once or ten times. A
 * payment is never refused and never forgotten: the answer either gives the consult or leaves on the booking what is owed back
 * (`refund_*`), in the same transaction. WP-13 settles that and writes its own rows after this one.
 *
 * Order of the locks: the person, the slot, the booking, the consult. The booking is read once without a lock to learn whose it
 * is and which slot it has; everything that decides is read again under the locks. A debt is written once: a booking whose debt
 * was decided for an earlier payment is not opened again, or the first payment would go back twice.
 *
 * "A doctor now" has no time: paid, it stands in the line (Support\JoinLine), and BookingConfirmed is not told, because nothing is confirmed.
 */
final class ConfirmBooking
{
    public function __construct(
        private readonly PersonGuard $guard,
        private readonly BookablePerson $bookable,
        private readonly UpcomingBookings $upcoming,
        private readonly SlotDesk $slots,
        private readonly DoctorOfOwnSide $ownSide,
        private readonly JoinLine $line,
        private readonly MoveConsult $moveConsult,
        private readonly BookedReferral $referral,
        private readonly BookingNotices $notices,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @throws ModelNotFoundException no booking has this id */
    public function handle(string $bookingId, PaidBy $paidBy, ?User $actor = null): ConfirmAnswer
    {
        return DB::transaction(function () use ($bookingId, $paidBy, $actor): ConfirmAnswer {
            $seen = Booking::query()->findOrFail($bookingId, ['id', 'person_id', 'slot_id']);
            $this->guard->hold($seen->person_id);
            $slotStatus = $seen->slot_id === null ? null : $this->slots->lock($seen->slot_id);
            $booking = Booking::query()->whereKey($bookingId)->lockForUpdate()->firstOrFail();

            $status = BookingStatus::from($booking->status);
            $hasAnswer = $booking->refund_decided_at !== null
                || ! in_array($status, [BookingStatus::PendingPayment, BookingStatus::Expired, BookingStatus::Cancelled], true);
            if ($hasAnswer) {
                return ConfirmAnswer::Already;
            }
            if ($status === BookingStatus::Cancelled) {
                return $this->owe($booking, ConfirmAnswer::CancelledBefore, $paidBy, $actor);
            }

            $wasHeld = $status === BookingStatus::PendingPayment;
            if ($seen->slot_id === null) {
                return $this->intoTheLine($booking, $wasHeld, $paidBy, $actor);
            }
            if (! $this->canStillTakePlace($booking) || ! ($wasHeld ? $slotStatus === SlotStatus::Held : $this->takeBack($booking))) {
                if ($wasHeld) {
                    $booking->transitionTo(BookingStatus::Expired, 'paid_too_late', $actor);
                    $this->slots->free($seen->slot_id);
                }

                return $this->owe($booking, ConfirmAnswer::TooLate, $paidBy, $actor);
            }

            return $this->confirm($booking, $wasHeld ? ConfirmAnswer::Confirmed : ConfirmAnswer::Retaken, $paidBy, $actor);
        }, 3);
    }

    /** The consult starts to wait for a doctor. No shift runs any more, or the person cannot be booked for: everything is owed back. */
    private function intoTheLine(Booking $booking, bool $wasHeld, PaidBy $paidBy, ?User $actor): ConfirmAnswer
    {
        if (! $this->bookable->is($booking->person_id) || ! $this->line->isPossible($booking)) {
            if ($wasHeld) {
                $booking->transitionTo(BookingStatus::Expired, 'paid_too_late', $actor);
            }

            return $this->owe($booking, ConfirmAnswer::TooLate, $paidBy, $actor);
        }
        $answer = $wasHeld ? ConfirmAnswer::Confirmed : ConfirmAnswer::Retaken;
        $from = $booking->status;
        $booking->transitionTo(BookingStatus::InQueue, $paidBy->word, $actor);
        $this->line->add($booking);
        $this->moveConsult->handle($booking->id, 'waiting');
        $this->audit->audit('booking.in_line', $booking, ['status' => $from], ['status' => $booking->status, 'answer' => $answer->value, 'paid_by' => $paidBy->word]);
        $this->notices->patient($booking, BookingNotices::QUEUE_IN_LINE);

        return $answer;
    }

    /** The time has not begun, the person may be booked for and is not on the side of the doctor, and they have no other consult at that time. */
    private function canStillTakePlace(Booking $booking): bool
    {
        return $booking->scheduled_start !== null && $booking->scheduled_start->greaterThan($this->clock->now())
            && $this->bookable->is($booking->person_id)
            && ! $this->ownSide->is((string) $booking->doctor_id, $booking->person_id)
            && ! $this->upcoming->clashes($booking->person_id, (string) $booking->slot_id, $booking->id);
    }

    /** The hold had run out: the time is ours again if nobody took it and it can still be sold. */
    private function takeBack(Booking $booking): bool
    {
        $now = $this->clock->now();

        return $this->slots->hold((string) $booking->slot_id, $booking->mode === 'audio' ? 'audio' : 'video', $now->addMinute(), $now) !== null;
    }

    private function confirm(Booking $booking, ConfirmAnswer $answer, PaidBy $paidBy, ?User $actor): ConfirmAnswer
    {
        $from = $booking->status;
        $booking->transitionTo(BookingStatus::Confirmed, $paidBy->word, $actor);
        $this->slots->take((string) $booking->slot_id, $booking->id);
        $this->moveConsult->handle($booking->id, 'waiting');
        $this->referral->confirmed($booking);
        $this->audit->audit('booking.confirmed', $booking, ['status' => $from], ['status' => $booking->status, 'answer' => $answer->value, 'paid_by' => $paidBy->word]);
        $this->notices->patient($booking, BookingNotices::CONFIRMED);
        $this->notices->doctor($booking, BookingNotices::FOR_DOCTOR_NEW);
        DB::afterCommit(static fn () => BookingConfirmed::dispatch($booking->id));

        return $answer;
    }

    /** All of it goes back. A person who may not be booked for any more is told nothing: the office list shows the row. */
    private function owe(Booking $booking, ConfirmAnswer $answer, PaidBy $paidBy, ?User $actor): ConfirmAnswer
    {
        $owed = ['refund_bp' => RefundShare::ALL, 'refund_reason' => RefundReason::HoldExpiredPaid->value, 'refund_decided_at' => $this->clock->now()];
        $booking->forceFill($owed)->save();
        $this->audit->audit('booking.paid_too_late', $booking, [], [...$owed, 'answer' => $answer->value, 'paid_by' => $paidBy->word]);
        if ($this->bookable->is($booking->person_id)) {
            $this->notices->patient($booking, $booking->slot_id === null ? BookingNotices::QUEUE_PAID_TOO_LATE : BookingNotices::PAID_TOO_LATE);
        }

        return $answer;
    }
}
