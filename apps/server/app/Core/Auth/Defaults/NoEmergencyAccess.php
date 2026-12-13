<?php

declare(strict_types=1);

namespace App\Core\Auth\Defaults;

use App\Core\Auth\Contracts\EmergencyAccessResolver;
use App\Models\User;

/** Deny by default (FR-FND-01): no break-glass window exists until the real resolver is bound. */
final class NoEmergencyAccess implements EmergencyAccessResolver
{
    public function hasOpenWindow(User $user, string $personId): bool
    {
        return false;
    }
}
