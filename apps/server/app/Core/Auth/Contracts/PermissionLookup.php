<?php

declare(strict_types=1);

namespace App\Core\Auth\Contracts;

use App\Models\User;

/**
 * The permission keys a user holds: the union of the user's active roles' sets (spec/03 principle 3, plan-WP-07
 * decisions 32 and 34, R9). Used by the Gate and by the shared `auth.permissions` prop (display only; the server
 * authorises). Bound to a default that grants nothing until Foundation plugs in.
 */
interface PermissionLookup
{
    /** @return list<string> sorted permission keys */
    public function permissionsFor(User $user): array;
}
