<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Foundation\Support\AccessProblem;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\TwoStepForcer;
use Illuminate\Support\Facades\DB;

/**
 * Grants a role (plan-WP-07 decision 19 with R17; plan-WP-03 decision 5). It starts with the no-op UPDATE of the user
 * row, so two grants (or a grant and a two-step change) on one user wait for each other instead of deadlocking. A
 * role off `two_step.roles_may_disable` turns two-step on and sets `users.two_factor_required` in the same
 * transaction (TwoStepForcer), with the audit rows. Retried once on a serialization failure at REPEATABLE READ.
 * The database still refuses a role of another account kind (user_roles_kind_guard) and, at COMMIT, a login with
 * two-step off holding a role outside PAT, FAD, DOC, DUT.
 *
 * No staff role for a login without a phone number (staff_without_number): where two people are needed, one human with two logins is
 * known by the number alone (users_same_person). What got here by another way is named once a day (StaffWithoutNumberJob).
 *
 * Who may call it: no WP-07 route does. WP-09's role assignment route (AD-08) carries the role permission and
 * `step_up`; seeders and the sample data call it from the console.
 */
final class GrantRole
{
    public function __construct(
        private readonly SecondStepLock $lock,
        private readonly TwoStepForcer $forcer,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws AccessProblem staff_without_number (422) */
    public function handle(User $user, string $roleCode, ?User $grantedBy = null, ?string $scopeType = null, ?string $scopeId = null): UserRole
    {
        return DB::transaction(function () use ($user, $roleCode, $grantedBy, $scopeType, $scopeId): UserRole {
            $this->lock->lockUser($user->id);

            $role = Role::query()->where('code', $roleCode)->firstOrFail(['id', 'account_kind']);
            $roleId = $role->id;
            // Read under the lock, not from the copy in hand.
            if ($role->account_kind === 'staff' && DB::table('users')->where('id', $user->id)->whereNull('phone_hash')->exists()) {
                throw new AccessProblem('staff_without_number', 422, 'roles');
            }
            $grant = UserRole::query()->create([
                'user_id' => $user->id,
                'role_id' => $roleId,
                'scope_type' => $scopeType,
                'scope_id' => $scopeId,
                'granted_by' => $grantedBy?->id,
            ]);
            $this->audit->audit('user_role.granted', $grant, after: [
                'user_id' => $user->id, 'role_id' => $roleId, 'scope_type' => $scopeType, 'scope_id' => $scopeId,
                'granted_by_id' => $grantedBy?->id,
            ]);
            $this->forcer->apply($user);

            return $grant;
        }, 2);
    }
}
