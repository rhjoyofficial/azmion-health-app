<?php

declare(strict_types=1);

namespace App\Modules\Booking\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** A booking has another time, by the patient or because the doctor cannot come, or another doctor at the same time. Sent after the commit. It names the booking and nothing of the patient; who listens (WP-15: reminders) reads the rest again. */
final readonly class BookingMoved
{
    use Dispatchable;

    public function __construct(public string $bookingId) {}
}
