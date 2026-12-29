<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Modules\Booking\Contracts\CallDoor;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Models\Consult;

/** The address of the call of a booking, while somebody may still come into its room and calls are switched on. */
final readonly class WayToCall implements CallDoor
{
    public function __construct(private PracticeLock $lock) {}

    public function forPatient(string $bookingId, string $personId): ?string
    {
        $consult = $this->openConsult($bookingId);

        return $consult === null ? null : route('app.people.consults.call.show', ['person' => $personId, 'consult' => $consult], absolute: false);
    }

    public function forDoctor(string $bookingId): ?string
    {
        $consult = $this->openConsult($bookingId);

        return $consult === null ? null : route('console.consults.call.show', ['consult' => $consult], absolute: false);
    }

    private function openConsult(string $bookingId): ?string
    {
        if (! $this->lock->isOpen()) {
            return null;
        }

        return Consult::query()->where('booking_id', $bookingId)->whereIn('status', ConsultStatus::OPEN)->first(['id'])?->id;
    }
}
