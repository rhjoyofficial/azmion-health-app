<?php

declare(strict_types=1);

namespace App\Modules\Payments\Listeners;

use App\Modules\Booking\Events\UnpaidBookingEnded;
use App\Modules\Payments\Jobs\LetGoOfBookingBasketsJob;

/** An unpaid booking is over: the wallet part and the dues are free now, not at the next sweep (plan-WP-13 decision 14). */
final class LetGoOfEndedBooking
{
    public function handle(UnpaidBookingEnded $event): void
    {
        LetGoOfBookingBasketsJob::dispatch($event->bookingId);
    }
}
