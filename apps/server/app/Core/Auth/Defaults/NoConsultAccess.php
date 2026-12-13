<?php

declare(strict_types=1);

namespace App\Core\Auth\Defaults;

use App\Core\Auth\Contracts\ConsultAccessResolver;
use App\Models\User;

/** Deny by default (FR-FND-01): no consult gives access until the real resolver is bound. */
final class NoConsultAccess implements ConsultAccessResolver
{
    public function hasConsultWith(User $user, string $personId): bool
    {
        return false;
    }
}
