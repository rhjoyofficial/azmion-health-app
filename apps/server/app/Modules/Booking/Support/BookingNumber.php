<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use Illuminate\Support\Facades\DB;

/**
 * BK-<Dhaka year>-<at least 6 digits> (plan-WP-03 decision 11). The count is a database sequence: no two bookings wait for each
 * other, it never starts again in a new year, and a booking that was rolled back leaves a gap.
 */
final class BookingNumber
{
    public function __construct(private readonly Clock $clock) {}

    public function next(): string
    {
        return sprintf('BK-%s-%06d', DhakaTime::toDhaka($this->clock->now())->format('Y'), (int) DB::scalar("SELECT nextval('booking_number_seq')"));
    }
}
