<?php

declare(strict_types=1);

namespace App\Core\Auth\Contracts;

use App\Models\User;

/**
 * Is this user the doctor of a consult with this person, inside the consult window (spec/03 RL-01 a)?
 * Bound to a deny-all default until the Consults module plugs in.
 */
interface ConsultAccessResolver
{
    public function hasConsultWith(User $user, string $personId): bool;
}
