<?php

declare(strict_types=1);

namespace App\Modules\Booking\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** A paid booking was cancelled, by the patient, the office or the system. Sent after the commit. It names the booking and nothing of the patient; who listens (WP-15: reminders) reads the rest again. */
final readonly class BookingCancelled
{
    use Dispatchable;

    public function __construct(public string $bookingId) {}
}
