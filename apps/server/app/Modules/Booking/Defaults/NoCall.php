<?php

declare(strict_types=1);

namespace App\Modules\Booking\Defaults;

use App\Modules\Booking\Contracts\CallDoor;

/** Without the Calls module there is no call to lead to. */
final class NoCall implements CallDoor
{
    public function forPatient(string $bookingId, string $personId): ?string
    {
        return null;
    }

    public function forDoctor(string $bookingId): ?string
    {
        return null;
    }
}
