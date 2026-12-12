<?php

declare(strict_types=1);

namespace App\Core\Auth\Contracts;

use App\Models\User;

/**
 * Does this user hold an open emergency access window on this person (break-glass, spec/03 RL-03, A16)?
 * Bound to a deny-all default until the module that owns emergency_accesses plugs in.
 */
interface EmergencyAccessResolver
{
    public function hasOpenWindow(User $user, string $personId): bool;
}
