<?php

declare(strict_types=1);

namespace App\Modules\Booking\Contracts;

/**
 * The way from a booking into its call (plan-WP-16 decision 8). Bound by the Calls module, because only that knows whether anybody
 * may come in; the call page asks every right again. Null: the page shows no way in.
 */
interface CallDoor
{
    public function forPatient(string $bookingId, string $personId): ?string;

    public function forDoctor(string $bookingId): ?string;
}
