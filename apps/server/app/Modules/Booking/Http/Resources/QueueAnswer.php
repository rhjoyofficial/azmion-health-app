<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Resources;

use App\Models\User;
use App\Modules\Booking\Http\Support\BookingParts;
use App\Modules\Booking\Support\QueuePlace;
use App\Modules\Doctors\Support\BookedWith;

/** `QueuePlace` of openapi.yaml: where a patient of "a doctor now" stands, for the app. */
final class QueueAnswer
{
    public function __construct(private readonly BookingParts $parts, private readonly BookedWith $with) {}

    /** @return array<string, mixed> */
    public function of(User $viewer, QueuePlace $place): array
    {
        $booking = $place->booking;
        $doctor = $place->word === QueuePlace::ASSIGNED && $booking->doctor_id !== null ? $this->with->introduced($booking->doctor_id) : null;
        $leave = $this->parts->leaveOffer($viewer, $booking, $place->entry);

        return [
            'booking_id' => $booking->id,
            'person_id' => $booking->person_id,
            'state' => $place->word,
            'status' => $booking->status,
            'ahead' => $place->ahead,
            'wait_minutes' => $place->waitMinutes,
            'wait_until' => $place->word === QueuePlace::WAITING ? $place->entry?->max_wait_until->toIso8601ZuluString() : null,
            'doctor' => $doctor === null ? null : ['name' => $doctor['name'], 'degrees' => $doctor['degrees'], 'bmdc_number' => $doctor['bmdcNumber']],
            'fee_taka' => $booking->fee_taka,
            'leave_share_bp' => $leave['shareBp'] ?? null,
            'leave_taka' => $leave['shareTaka'] ?? null,
        ];
    }
}
