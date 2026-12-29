<?php

declare(strict_types=1);

namespace App\Modules\Payments\Listeners;

use App\Modules\Booking\Events\BookingCancelled;
use App\Modules\Payments\Jobs\SettleBookingDebtsJob;

/** A paid booking was cancelled: its money goes back now, not at the next round (plan-WP-13 decision 21). */
final class SettleDebtOfCancelledBooking
{
    public function handle(BookingCancelled $event): void
    {
        SettleBookingDebtsJob::dispatch($event->bookingId);
    }
}
