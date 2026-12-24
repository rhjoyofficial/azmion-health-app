<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;

/**
 * `first` or `follow_up` (FR-BKG-13, plan-WP-12 decision 20): did this person have a completed consult with this doctor here?
 * `bmdc_follow_up` goes with a visit in person before, which we cannot know: it is not given.
 */
final class BookingLabel
{
    public static function for(string $personId, string $doctorId): string
    {
        return Booking::query()->where('person_id', $personId)->where('doctor_id', $doctorId)->where('status', BookingStatus::Completed->value)->exists()
            ? 'follow_up' : 'first';
    }
}
