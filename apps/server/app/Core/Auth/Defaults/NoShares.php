<?php

declare(strict_types=1);

namespace App\Core\Auth\Defaults;

use App\Core\Auth\Contracts\ShareResolver;
use App\Models\User;

/** Deny by default (FR-FND-01): no share exists until the real resolver is bound. */
final class NoShares implements ShareResolver
{
    public function hasShare(User $user, string $personId, string $scope, ?string $itemId = null): bool
    {
        return false;
    }
}
