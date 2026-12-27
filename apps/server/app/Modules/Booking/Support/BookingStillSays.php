<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Notify\Contracts\StillTrue;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use Carbon\CarbonImmutable;

/**
 * Is a text about a booking still true when it leaves (plan-WP-15 decision 13)? The sender puts the start the text speaks of into
 * `valid_until`, so a text about the old time does not go out after the booking was moved.
 */
final class BookingStillSays implements StillTrue
{
    public function isStillTrue(string $id, string $templateKey, ?CarbonImmutable $validUntil): bool
    {
        $booking = Booking::query()->find($id, ['id', 'status', 'scheduled_start', 'doctor_out_since']);
        if ($booking === null) {
            return false;
        }
        if (in_array($templateKey, [BookingNotices::CANCELLED, BookingNotices::FOR_DOCTOR_CANCELLED], true)) {
            return $booking->status === BookingStatus::Cancelled->value;
        }

        return $booking->status === BookingStatus::Confirmed->value
            && $validUntil !== null && $booking->scheduled_start?->equalTo($validUntil) === true
            && ($templateKey !== BookingNotices::DOCTOR_CANNOT_COME || $booking->doctor_out_since !== null);
    }
}
