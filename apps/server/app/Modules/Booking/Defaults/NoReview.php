<?php

declare(strict_types=1);

namespace App\Modules\Booking\Defaults;

use App\Models\User;
use App\Modules\Booking\Contracts\ReviewDoor;

/** Without the Support module nobody asks how a consult was. */
final class NoReview implements ReviewDoor
{
    public function forPatient(User $viewer, string $bookingId): ?string
    {
        return null;
    }

    public function forDoctor(User $doctor, string $bookingId): ?array
    {
        return null;
    }
}
