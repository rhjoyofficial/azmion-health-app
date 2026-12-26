<?php

declare(strict_types=1);

namespace App\Modules\Booking\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** A booking is paid and stands: the doctor can be waited for. Sent after the commit, once for each confirmation. It names the booking and nothing of the patient; who listens (WP-15: reminders) reads the rest again. */
final readonly class BookingConfirmed
{
    use Dispatchable;

    public function __construct(public string $bookingId) {}
}
