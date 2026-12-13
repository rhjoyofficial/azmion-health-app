<?php

declare(strict_types=1);

namespace App\Core\Auth\Defaults;

use App\Core\Auth\Contracts\ActingForResolver;
use App\Models\User;

/** Deny by default (FR-FND-01): nobody acts for anyone until the real resolver is bound. */
final class NobodyActsFor implements ActingForResolver
{
    public function actsFor(User $user, string $personId): bool
    {
        return false;
    }
}
