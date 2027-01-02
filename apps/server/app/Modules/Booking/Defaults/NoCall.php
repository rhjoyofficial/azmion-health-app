<?php

declare(strict_types=1);

namespace App\Modules\Booking\Defaults;

use App\Models\User;
use App\Modules\Booking\Contracts\CallDoor;

/** Without the Calls module there is no call to lead to. */
final class NoCall implements CallDoor
{
    public function forPatient(User $viewer, string $bookingId, string $personId): ?string
    {
        return null;
    }

    public function isOpen(string $bookingId): bool
    {
        return false;
    }

    public function forDoctor(User $doctor, string $bookingId): ?string
    {
        return null;
    }

    public function recordingForPatient(User $viewer, string $bookingId, string $personId): ?string
    {
        return null;
    }

    public function recordingForDoctor(User $doctor, string $bookingId): ?string
    {
        return null;
    }
}
