<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Policies;

use App\Core\Auth\BasePolicy;
use App\Models\User;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Foundation\Support\PermissionSet;
use Illuminate\Support\Facades\Gate;

/**
 * Legal holds are the admins' alone (plan-WP-08 decisions 34 and 40). Holding the key is necessary, never enough: any
 * other role gets no, whatever keys it was given.
 */
final class LegalHoldPolicy extends BasePolicy
{
    public const string KEY = 'foundation.legal_holds.manage';

    public function __construct(private readonly PermissionSet $permissions) {}

    public function viewAny(User $user): bool
    {
        return $this->manages($user);
    }

    public function create(User $user): bool
    {
        return $this->manages($user);
    }

    public function release(User $user, LegalHold $hold): bool
    {
        return $this->manages($user);
    }

    private function manages(User $user): bool
    {
        return Gate::forUser($user)->allows(self::KEY) && in_array('ADM', $this->permissions->rolesFor($user), true);
    }
}
