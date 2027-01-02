<?php

declare(strict_types=1);

namespace App\Modules\Booking\Defaults;

use App\Models\User;
use App\Modules\Booking\Contracts\AlertDoor;

/** Without the Vault module nobody knows of a value. */
final class NoAlerts implements AlertDoor
{
    public function mayKnow(User $viewer, string $alertId): bool
    {
        return false;
    }
}
