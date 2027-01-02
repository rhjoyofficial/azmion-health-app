<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Enums\QueueStatus;
use App\Modules\Booking\Events\BookingCancelled;
use App\Modules\Booking\Events\OfferChanged;
use App\Modules\Booking\Events\QueueMoved;
use App\Modules\Booking\Events\UnpaidBookingEnded;
use App\Modules\Booking\Jobs\TickInstantQueueJob;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Calls\Actions\GiveConsultDoctor;
use App\Modules\Calls\Actions\MoveConsult;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Support\DutyAvailabilityPort;
use App\Modules\Doctors\Support\DutySeat;
use App\Modules\Doctors\Support\DutySeats;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The one door that ends an instant patient or puts them back into the line, and that frees the seat of the doctor (plan-WP-12 decision
 * 40). Leaving, cancelling, a wait that is over, a no-show, the end of the consult, the end of a shift and the supervisor all come
 * through here, and nobody else calls DutyAvailabilityPort::markFree().
 *
 * The seat is read first without a lock; then the rows are taken in the order seat, booking, entry, consult, and read again. When the
 * doctor of the patient changed in between, another seat than ours is concerned: the transaction ends without a change and begins anew.
 * The caller decides under the locks ($decide), so what it decides from is what is written over.
 */
final class PatientLine
{
    private const int TRIES = 3;

    public function __construct(
        private readonly DutySeats $seats,
        private readonly DutyAvailabilityPort $duty,
        private readonly MoveConsult $moveConsult,
        private readonly GiveConsultDoctor $giveDoctor,
        private readonly BookingNotices $notices,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * Ends the consult. The seat of a doctor who had said yes becomes free.
     *
     * @param  Closure(Booking, QueueEntry|null, DutySeat|null): ?LineEnd  $decide  null: nothing is to be done; it may throw a refusal. The
     *                                                                              entry is null while the booking is unpaid
     * @param  (Closure(): void)|null  $first  what has to be locked before the seat: the login of whoever asks
     * @return bool it ended here
     */
    public function end(string $bookingId, Closure $decide, ?Closure $first = null): bool
    {
        return $this->under($bookingId, $first, function (Booking $booking, ?QueueEntry $entry, ?DutySeat $seat) use ($decide): bool {
            $end = $decide($booking, $entry, $seat);
            if ($end === null) {
                return false;
            }
            $this->write($booking, $entry, $seat, $end);

            return true;
        });
    }

    /**
     * The doctor who had said yes does not come: the patient stands in the line again, with the time already waited, and is given at
     * least three more offers. The seat becomes "away", or the same patient would be offered to the same absent doctor again.
     *
     * @param  string  $reason  a word of the code, for the history of the booking
     * @param  (Closure(Booking, QueueEntry, DutySeat|null): bool)|null  $still  asked under the locks; false: leave everything as it is
     * @param  (Closure(): void)|null  $first  what has to be locked before the seat
     */
    public function backInLine(string $bookingId, string $reason, int $acceptSeconds, ?User $by = null, ?string $words = null, ?Closure $still = null, ?Closure $first = null): bool
    {
        return $this->under($bookingId, $first, function (Booking $booking, ?QueueEntry $entry, ?DutySeat $seat) use ($reason, $acceptSeconds, $by, $words, $still): bool {
            if ($entry === null || $entry->status !== QueueStatus::Assigned->value || $booking->status !== BookingStatus::Assigned->value
                || ($still !== null && ! $still($booking, $entry, $seat))) {
                return false;
            }
            $doctorId = $booking->doctor_id;
            $booking->forceFill(['doctor_id' => null, 'label' => 'first'])->transitionTo(BookingStatus::InQueue, $reason, $by);
            $this->update($entry, [
                'status' => QueueStatus::Waiting->value, 'assigned_doctor_id' => null, 'assigned_at' => null, 'assigned_how' => null, 'attention_at' => null,
                'max_wait_until' => $entry->max_wait_until->max($this->clock->now()->addSeconds(3 * $acceptSeconds)),
            ]);
            $this->giveDoctor->handle($booking->id, null, null, $booking->label);
            if ($seat !== null) {
                $this->duty->markAway($seat->id, $reason);
            }
            $this->audit->audit('booking.back_in_line', $booking, ['status' => BookingStatus::Assigned->value, 'doctor_id' => $doctorId], ['status' => $booking->status, 'doctor_id' => null], $words ?? $reason);
            $this->notices->patient($booking, BookingNotices::QUEUE_BACK_IN_LINE);
            if ($doctorId !== null) {
                self::offerGone($doctorId, $entry->id);
            }
            $this->tell($booking->id);

            return true;
        });
    }

    /**
     * Holds the seat, the booking and the place in the line until the transaction of the caller ends, and changes nothing: for the call,
     * which goes on to lock the consult. What it does afterwards through end() then waits for nobody.
     */
    public function hold(string $bookingId): void
    {
        $this->under($bookingId, null, static fn (): bool => true);
    }

    /** @param  Closure(Booking, QueueEntry|null, DutySeat|null): bool  $work */
    private function under(string $bookingId, ?Closure $first, Closure $work): bool
    {
        for ($try = 0; $try < self::TRIES; $try++) {
            $answer = DB::transaction(function () use ($bookingId, $first, $work): ?bool {
                if ($first !== null) {
                    $first();
                }
                $seen = QueueEntry::query()->where('booking_id', $bookingId)->first();
                $seat = $seen !== null && self::hasDoctor($seen) ? $this->seats->lock((string) $seen->duty_shift_id, (string) $seen->assigned_doctor_id) : null;
                // Written without a change: a row that is only locked does not stop the later one at REPEATABLE READ.
                DB::update('UPDATE bookings SET updated_at = updated_at WHERE id = ?', [$bookingId]);
                $booking = Booking::query()->findOrFail($bookingId);
                DB::update('UPDATE queue_entries SET updated_at = updated_at WHERE booking_id = ?', [$bookingId]);
                $entry = QueueEntry::query()->where('booking_id', $bookingId)->first();
                if ($entry !== null && self::hasDoctor($entry) && ($seat?->doctorId !== $entry->assigned_doctor_id || $seat?->shiftId !== $entry->duty_shift_id)) {
                    return null;
                }

                return $work($booking, $entry, $entry !== null && self::hasDoctor($entry) ? $seat : null);
            }, 3);
            if ($answer !== null) {
                return $answer;
            }
        }

        throw new RuntimeException("the doctor of booking {$bookingId} changes faster than it can be ended");
    }

    private function write(Booking $booking, ?QueueEntry $entry, ?DutySeat $seat, LineEnd $end): void
    {
        $now = $this->clock->now();
        $from = $booking->status;
        $wasPaid = $from !== BookingStatus::PendingPayment->value;
        $after = [
            ...($end->booking === BookingStatus::Cancelled ? ['cancelled_at' => $now, 'cancelled_by' => $end->by?->id, 'cancel_reason' => $end->words] : []),
            ...($end->owed === null ? [] : [
                'refund_bp' => $end->owed->bp, 'refund_reason' => $end->owed->reason->value, 'refund_decided_at' => $now, 'refund_to' => $end->refundTo,
            ]),
        ];
        $booking->forceFill($after)->transitionTo($end->booking, $end->reason, $end->by);
        if ($entry !== null) {
            $offeredTo = self::hasDoctor($entry) ? $entry->assigned_doctor_id : $entry->offered_doctor_id;
            $this->update($entry, ['status' => $end->entry->value, 'ended_at' => $now, 'offered_doctor_id' => null, 'offer_expires_at' => null, 'offered_by' => null, 'attention_at' => null]);
            if ($offeredTo !== null) {
                self::offerGone($offeredTo, $entry->id);
            }
        }
        if ($end->booking !== BookingStatus::Completed) {
            $this->moveConsult->handle($booking->id, 'cancelled');
        }
        if ($seat?->availability === DutyAvailability::Busy) {
            $this->duty->markFree($seat->id);
        }
        $this->audit->audit($end->booking === BookingStatus::Cancelled ? 'booking.cancelled' : 'booking.ended', $booking, ['status' => $from], ['status' => $booking->status, ...$after]);
        if ($end->notice !== null) {
            $this->notices->patient($booking, $end->notice);
        }
        if (! $wasPaid) {
            DB::afterCommit(static fn () => UnpaidBookingEnded::dispatch($booking->id));
        } elseif ($end->booking !== BookingStatus::Completed) {
            // The refund starts with it.
            DB::afterCommit(static fn () => BookingCancelled::dispatch($booking->id));
        }
        $this->tell($booking->id);
    }

    /** @param  array<string, mixed>  $values */
    private function update(QueueEntry $entry, array $values): void
    {
        $entry->forceFill($values)->save();
    }

    /** The page of the patient asks again, and the runner looks at once: somebody waits, or a doctor is free. */
    private function tell(string $bookingId): void
    {
        DB::afterCommit(static function () use ($bookingId): void {
            rescue(static fn () => event(new QueueMoved($bookingId)));
            TickInstantQueueJob::dispatch();
        });
    }

    /** The page of this doctor asks again: the offer or the patient is not theirs any more. */
    public static function offerGone(string $doctorId, string $entryId): void
    {
        DB::afterCommit(static fn () => rescue(static fn () => event(new OfferChanged($doctorId, $entryId, isOpen: false))));
    }

    private static function hasDoctor(QueueEntry $entry): bool
    {
        return $entry->status === QueueStatus::Assigned->value;
    }

    /** The moment as the database compares it: a query drops the microseconds of a date. */
    public static function text(CarbonImmutable $at): string
    {
        return $at->format('Y-m-d H:i:s.uP');
    }
}
