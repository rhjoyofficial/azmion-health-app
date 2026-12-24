<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Support;

use App\Modules\Booking\Models\Booking;
use LogicException;

/**
 * The form and the recording as the patient's side sees them: on the page of the steps and on the page of the booking.
 *
 * NOT BUILT YET: the lead fixed the signatures, so that group B writes against them; group C fills them in.
 */
final class IntakeParts
{
    /** @return array<string, mixed>|null IntakeStep of types/booking-pages.d.ts; null for a booking that ended before it had a form */
    public function form(Booking $booking): ?array
    {
        throw new LogicException("group C of WP-12a builds the form of {$booking->id}");
    }

    /** @return array<string, mixed>|null VoiceStep; null for a booking that ended without a recording */
    public function voice(Booking $booking): ?array
    {
        throw new LogicException("group C of WP-12a builds the recording of {$booking->id}");
    }
}
