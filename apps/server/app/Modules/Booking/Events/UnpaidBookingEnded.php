<?php

declare(strict_types=1);

namespace App\Modules\Booking\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** A booking that waited for its payment is over: given up, or its kept time ran out. Sent after the commit. Payments lets go of what it put aside for it. */
final readonly class UnpaidBookingEnded
{
    use Dispatchable;

    public function __construct(public string $bookingId) {}
}
