<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use Illuminate\Support\Facades\DB;

/** How the consult of an alert stands, for the Vault module: whose it is, whether it still can begin, and whether the two have heard each other. */
final readonly class AlertCall
{
    private function __construct(public string $bookingId, public string $consultId, public ?string $doctorId, public bool $isWaiting, public bool $isHeld) {}

    public static function of(string $bookingId): self
    {
        $booking = Booking::query()->findOrFail($bookingId, ['id', 'doctor_id', 'status']);
        $status = BookingStatus::from($booking->status);

        return new self($booking->id, (string) DB::table('consults')->where('booking_id', $booking->id)->value('id'), $booking->doctor_id,
            $status === BookingStatus::Confirmed, in_array($status, [BookingStatus::InCall, BookingStatus::Completed], true));
    }
}
