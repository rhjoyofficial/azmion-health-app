<?php

declare(strict_types=1);

namespace App\Modules\Booking\Contracts;

use App\Models\User;

/**
 * Whether somebody may know of the dangerous value behind a booking (plan-WP-24 decision D24). Bound by the Vault module, which has the value
 * and knows who reads it: who helps with the bookings does not see the record by that. No: the page of the booking says nothing of an alert.
 */
interface AlertDoor
{
    public function mayKnow(User $viewer, string $alertId): bool;
}
