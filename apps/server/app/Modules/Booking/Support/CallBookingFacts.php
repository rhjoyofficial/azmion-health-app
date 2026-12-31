<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Enums\BookingStatus;
use Carbon\CarbonImmutable;

/** What the call needs to know of its booking, as plain values: no fee, no sign, nothing of the form. */
final readonly class CallBookingFacts
{
    public function __construct(
        public string $id,
        public BookingStatus $status,
        /** The start of a booked consult; for "a doctor now" the moment the doctor said yes, null while nobody has. */
        public ?CarbonImmutable $from,
        public bool $isInstant,
        public string $bookedBy,
        public bool $actingFor,
        public int $doctorGraceMinutes,
        public int $patientGraceMinutes,
        /** A doctor calls after a dangerous value: the patient did not book, so they are rung before they have said yes. */
        public bool $isAfterAlert,
    ) {}
}
