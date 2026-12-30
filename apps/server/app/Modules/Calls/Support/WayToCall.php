<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Modules\Booking\Contracts\CallDoor;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Models\Consult;

/** The address of the call of a booking, while somebody may still come into its room and calls are switched on. "A doctor now" has none before a doctor said yes. A doctor comes to the workspace, where the call is one part (plan-WP-19 decision 4). */
final readonly class WayToCall implements CallDoor
{
    public function __construct(private PracticeLock $lock) {}

    public function forPatient(string $bookingId, string $personId): ?string
    {
        $consult = $this->openConsult($bookingId);

        return $consult === null ? null : "/app/people/{$personId}/consults/{$consult}/call";
    }

    public function forDoctor(string $bookingId): ?string
    {
        $consult = $this->openConsult($bookingId);

        return $consult === null ? null : "/console/consults/{$consult}/work";
    }

    private function openConsult(string $bookingId): ?string
    {
        if (! $this->lock->isOpen()) {
            return null;
        }

        return Consult::query()->where('booking_id', $bookingId)->whereNotNull('doctor_id')->whereIn('status', ConsultStatus::OPEN)->first(['id'])?->id;
    }
}
