<?php

declare(strict_types=1);

namespace App\Core\Auth\Defaults;

use App\Core\Auth\Contracts\PermissionLookup;
use App\Models\User;

/** Deny by default (FR-FND-01): no permission exists until the real lookup is bound. */
final class NoPermissions implements PermissionLookup
{
    public function permissionsFor(User $user): array
    {
        return [];
    }
}
