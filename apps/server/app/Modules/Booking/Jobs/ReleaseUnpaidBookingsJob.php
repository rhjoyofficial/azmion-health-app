<?php

declare(strict_types=1);

namespace App\Modules\Booking\Jobs;

use App\Core\Time\Clock;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Events\UnpaidBookingEnded;
use App\Modules\Booking\Models\Booking;
use App\Modules\Doctors\Support\SlotDesk;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Every minute: a time that was held and not paid goes back on sale (plan-WP-12 decision 23). Each booking has a transaction
 * of its own, slot first, then the booking read again under its lock: a payment that came in between wins. The consult stays
 * at `pending_payment`, or a late payment could not bring the booking back (decision 21).
 *
 * The second pass is a safety net: held times that no live booking names. It should find nothing, so a find is a warning.
 */
final class ReleaseUnpaidBookingsJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 500;

    public int $timeout = 55;

    public function handle(SlotDesk $slots, Clock $clock): void
    {
        $due = Booking::query()->where('status', BookingStatus::PendingPayment->value)->where('pay_by', '<=', $clock->now())
            ->orderBy('pay_by')->limit(self::AT_ONCE)->get(['id', 'slot_id']);
        foreach ($due as $booking) {
            try {
                DB::transaction(fn () => $this->release($booking->id, $booking->slot_id, $slots, $clock), 3);
            } catch (Throwable $e) {
                // One booking that fails does not keep the times of the others.
                report($e);
            }
        }

        $forgotten = DB::transaction(fn (): array => $slots->freeForgotten(BookingStatus::LIVE), 3);
        if ($forgotten !== []) {
            Log::warning('booking.held_slots_without_booking', ['slot_ids' => $forgotten]);
        }
    }

    /** Lets one unpaid time go, if it is still unpaid and its hold is over. Inside a transaction. */
    public function release(string $bookingId, ?string $slotId, SlotDesk $slots, Clock $clock): void
    {
        if ($slotId !== null) {
            $slots->lock($slotId);
        }
        $booking = Booking::query()->whereKey($bookingId)->lockForUpdate()->first();
        if ($booking === null || $booking->status !== BookingStatus::PendingPayment->value || $booking->pay_by === null || $booking->pay_by->greaterThan($clock->now())) {
            return;
        }
        $booking->transitionTo(BookingStatus::Expired, 'hold_ran_out');
        if ($slotId !== null) {
            $slots->free($slotId);
        }
        DB::afterCommit(static fn () => UnpaidBookingEnded::dispatch($bookingId));
    }
}
