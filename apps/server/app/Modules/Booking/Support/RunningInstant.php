<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Enums\BookingKind;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;

/** The one live instant consult of a person: one that waits for its payment, stands in the line, has a doctor or is in the call. */
final class RunningInstant
{
    /** The words of the UNIQUE index bookings_one_instant_unique. */
    public const array LIVE = ['pending_payment', 'in_queue', 'assigned', 'in_call'];

    public function of(string $personId): ?Booking
    {
        return Booking::query()->where('person_id', $personId)->where('kind', BookingKind::Instant->value)->whereIn('status', self::LIVE)->first();
    }

    /** Where its patient goes on: to pay, or to the page that waits. */
    public static function address(Booking $booking): string
    {
        $page = "/app/people/{$booking->person_id}/bookings/{$booking->id}";

        return $booking->status === BookingStatus::PendingPayment->value ? $page : "{$page}/queue";
    }
}
