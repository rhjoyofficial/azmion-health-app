<?php

declare(strict_types=1);

namespace App\Modules\Booking\Contracts;

use App\Models\User;

/**
 * The way from the page of a booking to what is said about its consult (plan-WP-15 decisions 35 and 37). Bound by the Support module, which
 * asks every right again. Null: the page shows nothing about it.
 */
interface ReviewDoor
{
    /** The page of the review, while one can be given or is there. */
    public function forPatient(User $viewer, string $bookingId): ?string;

    /** @return array{isSent: bool, url: string}|null the doctor's own note about a consult they gave */
    public function forDoctor(User $doctor, string $bookingId): ?array;
}
