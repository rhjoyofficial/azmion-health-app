<?php

declare(strict_types=1);

namespace App\Core\Auth\Contracts;

use App\Models\User;

/**
 * Has this person shared with this user, for this scope, a share that is neither expired nor revoked
 * (spec/03 RL-01 b, access_grants.scope)? With $itemId the share must cover that one item (scope vault_item).
 * Bound to a deny-all default until the Vault module plugs in.
 */
interface ShareResolver
{
    public function hasShare(User $user, string $personId, string $scope, ?string $itemId = null): bool;
}
