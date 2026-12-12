<?php

declare(strict_types=1);

namespace App\Core\Auth\Contracts;

use App\Models\User;

/**
 * May this user act for this person (family adult for a dependant, caregiver within the scope the
 * patient chose; spec/03 RL-04, RL-05)? Bound to a deny-all default until the Accounts module plugs in.
 */
interface ActingForResolver
{
    public function actsFor(User $user, string $personId): bool;
}
