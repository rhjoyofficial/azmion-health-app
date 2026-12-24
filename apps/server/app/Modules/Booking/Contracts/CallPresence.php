<?php

declare(strict_types=1);

namespace App\Modules\Booking\Contracts;

/** Who was in the call of a booking (plan-WP-12 decision 41). WP-16 binds the answer; the no-show rule of 12b asks it. */
interface CallPresence
{
    public function of(string $bookingId): Presence;
}
