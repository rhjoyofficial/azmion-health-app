<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Contracts\BookingDebts;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * A debt on a booking becomes a refund (plan-WP-13 decision 21): right after a booking was cancelled, for that one, and every five
 * minutes for all that still wait. Twice does no harm: the booking says when it is settled.
 */
final class SettleBookingDebtsJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 200;

    public int $timeout = 55;

    /** @param string|null $bookingId null: every booking whose debt waits */
    public function __construct(public readonly ?string $bookingId = null) {}

    public function handle(SettleBookingDebts $settle, BookingDebts $bookings): void
    {
        if ($this->bookingId !== null) {
            $settle->handle($this->bookingId);

            return;
        }
        $after = null;
        do {
            $waiting = $bookings->waiting(self::AT_ONCE, $after);
            foreach ($waiting as $bookingId) {
                try {
                    $settle->handle($bookingId);
                } catch (Throwable $e) {
                    // One debt that fails does not keep the money of the others.
                    report($e);
                }
                $after = $bookingId;
            }
        } while (count($waiting) === self::AT_ONCE);
    }
}
