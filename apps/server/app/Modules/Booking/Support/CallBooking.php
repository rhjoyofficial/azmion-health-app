<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Booking\Enums\BookingKind;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Enums\QueueStatus;
use App\Modules\Booking\Enums\RefundReason;
use App\Modules\Booking\Events\BookingCancelled;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Calls\Actions\MoveConsult;
use App\Modules\Doctors\Support\SlotDesk;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The door through which a call moves its booking (plan-WP-16, "Every end"): confirmed or assigned, in the call, completed; or called
 * off with everything owed back, because the call never came about. Only the Calls module asks it, and it knows no call.
 *
 * lock() takes the front of the lock order: person, slot, booking; for "a doctor now", which has no slot, person, seat of the doctor,
 * booking, place in the line. Whoever locks a consult and may come here afterwards calls
 * lock() first, in the same transaction; the three writes call it themselves, which costs nothing the second time.
 *
 * "A doctor now" ends through PatientLine alone, which also ends the place in the line and frees the seat of the doctor.
 */
final class CallBooking
{
    private const array BEFORE_THE_CALL = [BookingStatus::Confirmed, BookingStatus::Assigned];

    public function __construct(
        private readonly PersonGuard $guard,
        private readonly SlotDesk $slots,
        private readonly PatientLine $line,
        private readonly MoveConsult $moveConsult,
        private readonly BookingNotices $notices,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function facts(string $bookingId): CallBookingFacts
    {
        $booking = Booking::query()->findOrFail($bookingId);
        $rules = RuleSnapshot::of($booking);

        return new CallBookingFacts(
            $booking->id,
            BookingStatus::from($booking->status),
            // Also after the call: back in the line, the moment is taken away with the doctor.
            $booking->scheduled_start ?? QueueEntry::query()->where('booking_id', $booking->id)->first(['assigned_at'])?->assigned_at,
            $booking->kind === BookingKind::Instant->value,
            $booking->booked_by_user_id,
            // A health worker who helped cannot tick for the patient either, so there too the yes may be given by voice (RL-16 d).
            $booking->acting_for || $booking->assisted_by_user_id !== null,
            $rules->doctorGraceMinutes,
            $rules->patientGraceMinutes,
            $booking->kind === BookingKind::AlertFollowup->value,
        );
    }

    /**
     * Booked consults whose start lies between the two moments and that are still before the call, the oldest first: those the no-show
     * rule could not judge are the work of the office.
     *
     * @return list<string> booking ids
     */
    public function stillBeforeTheCall(CarbonImmutable $from, CarbonImmutable $until, int $limit): array
    {
        return array_values(Booking::query()->whereIn('status', array_map(static fn (BookingStatus $one): string => $one->value, self::BEFORE_THE_CALL))
            ->whereBetween('scheduled_start', [$from, $until])->orderBy('scheduled_start')->orderBy('id')->limit($limit)->get(['id'])
            ->map(static fn (Booking $one): string => $one->id)->all());
    }

    public function lock(string $bookingId): void
    {
        $this->locked($bookingId);
    }

    /** The two hear each other: from now on it is no no-show, whatever happens. False when the booking ended meanwhile. */
    public function begin(string $bookingId, ?User $actor = null): bool
    {
        $booking = $this->locked($bookingId);
        if ($booking->status === BookingStatus::InCall->value) {
            return true;
        }
        if (! in_array(BookingStatus::from($booking->status), self::BEFORE_THE_CALL, true)) {
            return false;
        }
        $booking->transitionTo(BookingStatus::InCall, 'call_began', $actor);

        return true;
    }

    public function finish(string $bookingId, ?User $actor = null): void
    {
        $booking = $this->locked($bookingId);
        if ($booking->status === BookingStatus::Completed->value) {
            return;
        }
        if ($booking->kind === BookingKind::Instant->value) {
            $this->line->end($bookingId, static fn (): LineEnd => LineEnd::held($actor));
        } else {
            $booking->transitionTo(BookingStatus::Completed, 'call_ended', $actor);
        }
    }

    /**
     * The call never came about: everything the patient paid goes back, and the consult is cancelled with its booking. False when the
     * booking has ended or begun meanwhile, and then nothing is written.
     */
    public function callOff(string $bookingId, string $reason): bool
    {
        $why = RefundReason::tryFrom($reason);
        if ($why !== RefundReason::CallNotStarted && $why !== RefundReason::ConsentRefused) {
            throw new LogicException("a call is not called off because of {$reason}");
        }
        $booking = $this->locked($bookingId);
        if (! in_array(BookingStatus::from($booking->status), self::BEFORE_THE_CALL, true)) {
            return false;
        }
        if ($booking->kind === BookingKind::Instant->value) {
            $owed = $booking->fee_taka === 0 ? null : new RefundShare(RefundShare::ALL, $why);

            return $this->line->end($bookingId, static fn (): LineEnd => new LineEnd(BookingStatus::Cancelled, QueueStatus::Left, $why->value, $owed, notice: BookingNotices::QUEUE_ENDED));
        }
        $from = $booking->status;
        $now = $this->clock->now();
        $after = ['cancelled_at' => $now, ...($booking->fee_taka === 0 ? [] : ['refund_bp' => RefundShare::ALL, 'refund_reason' => $why->value, 'refund_decided_at' => $now])];
        $booking->forceFill($after)->transitionTo(BookingStatus::Cancelled, $why->value);
        if ($booking->slot_id !== null) {
            $this->slots->free($booking->slot_id);
        }
        $this->moveConsult->handle($booking->id, 'cancelled');
        $this->audit->audit('booking.cancelled', $booking, ['status' => $from], ['status' => $booking->status, ...$after]);
        $this->notices->patient($booking, BookingNotices::CANCELLED);
        $this->notices->doctor($booking, BookingNotices::FOR_DOCTOR_CANCELLED);
        DB::afterCommit(static fn () => BookingCancelled::dispatch($booking->id));

        return true;
    }

    private function locked(string $bookingId): Booking
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('the booking of a call is moved inside a transaction');
        }
        $seen = Booking::query()->findOrFail($bookingId, ['id', 'person_id', 'slot_id', 'kind']);
        $this->guard->hold($seen->person_id);
        if ($seen->kind === BookingKind::Instant->value) {
            $this->line->hold($bookingId);

            return Booking::query()->findOrFail($bookingId);
        }
        if ($seen->slot_id !== null) {
            $this->slots->lock($seen->slot_id);
        }

        // Written without a change, not only locked: at REPEATABLE READ the later of two would otherwise go on with what it read before.
        DB::update('UPDATE bookings SET updated_at = updated_at WHERE id = ?', [$bookingId]);

        return Booking::query()->findOrFail($bookingId);
    }
}
