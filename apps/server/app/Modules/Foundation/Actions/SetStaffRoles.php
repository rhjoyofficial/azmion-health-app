<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Models\StaffAccount;
use App\Modules\Foundation\Support\AccessGuard;
use App\Modules\Foundation\Support\AccessProblem;
use App\Modules\Foundation\Support\ActiveAdmins;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\SecurityNotices;
use App\Modules\Foundation\Support\StaffEnrolment;
use Illuminate\Support\Facades\DB;

/**
 * The roles of a staff user (plan-WP-09 decision 37, PUT /admin/staff/{user}/roles): ADM (foundation.roles.manage), a
 * fresh step-up, a reason, and the version of the set of active unscoped grants the page showed (ETag::ofSet
 * 'staff_roles'), compared AFTER the locks. The requested set is diffed with that set; RevokeRole and GrantRole do the
 * work inside this one transaction, so the last-admin guard of RevokeRole holds and a failure undoes every step.
 *
 * Refused, before any lock or write: a partner account (role_managed_by_partners, 403; decision 37 "only unscoped
 * staff-kind roles here", partner users and their roles come in WP-22; verifier round 2, R2-L1). Refused: the own
 * roles (cannot_change_own_roles, 403); PAT, FAD and CG, which the accounts module gives
 * (role_managed_by_accounts, 403); any other non-staff role (role_not_staff); an unknown code (unknown_role); ADM or a
 * role holding foundation.roles.manage for a user whose second step is not enrolled (second_step_not_enrolled); taking
 * ADM from the last admin who can sign in (last_admin, 409, from RevokeRole). When ADM is in play every admin row is
 * locked first, in the order RevokeRole uses, so two such saves wait for each other instead of deadlocking.
 * One audit row naming the codes added and removed; an ADM grant tells every admin.
 */
final class SetStaffRoles
{
    public const string SET = 'staff_roles';

    public function __construct(
        private readonly AccessGuard $guard,
        private readonly StaffEnrolment $enrolment,
        private readonly ActiveAdmins $admins,
        private readonly SecondStepLock $lock,
        private readonly GrantRole $grant,
        private readonly RevokeRole $revoke,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<array-key, string>  $codes
     *
     * @throws AccessProblem|AuthProblem|StaleWrite
     */
    public function handle(User $actor, User $target, array $codes, ?string $rolesVersion, string $reason): void
    {
        $reason = $this->guard->check($actor, PermissionKeys::ROLES_MANAGE, $reason);
        $this->guard->staffTarget($target);
        if ($target->account_kind !== 'staff') {
            // A partner account: its users and their roles come with the partner (WP-22), never a staff role here.
            throw new AccessProblem('role_managed_by_partners', 403, 'roles');
        }
        if ($actor->id === $target->id) {
            throw new AccessProblem('cannot_change_own_roles', 403, 'roles');
        }
        $codes = array_values(array_unique($codes));
        $roles = $this->roles($codes);

        DB::transaction(function () use ($actor, $target, $codes, $roles, $rolesVersion, $reason): void {
            if (in_array('ADM', $codes, true) || DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
                ->where('user_roles.user_id', $target->id)->where('roles.code', 'ADM')->whereNull('user_roles.revoked_at')->exists()) {
                $this->admins->lockAll();
            }
            $this->lock->lockUser($target->id);

            $held = self::heldRoles($target->id);
            if (! ETag::matches($rolesVersion, ETag::ofSet(self::SET, array_keys($held)))) {
                throw new StaleWrite;
            }
            $heldCodes = array_values($held);
            $added = array_values(array_diff($codes, $heldCodes));
            $removed = array_values(array_diff($heldCodes, $codes));
            sort($added, SORT_STRING);
            sort($removed, SORT_STRING);
            if ($added === [] && $removed === []) {
                return;
            }
            foreach ($added as $code) {
                if ($this->enrolment->roleNeedsEnrolment($roles[$code]->id, $code) && ! $this->enrolment->isEnrolled($target->id)) {
                    throw new AccessProblem('second_step_not_enrolled', 422, 'roles');
                }
            }

            $account = User::query()->findOrFail($target->id);
            foreach ($removed as $code) {
                $this->revoke->handle($account, $code);
            }
            foreach ($added as $code) {
                $this->grant->handle($account, $code, $actor);
            }
            $this->audit->audit('staff.roles_changed', StaffAccount::subject($target->id), ['roles' => $heldCodes],
                ['added' => $added, 'removed' => $removed], $reason);
            if (in_array('ADM', $added, true)) {
                SecurityNotices::sendToAdminsAfterCommit('security.admin_role_granted');
            }
        }, 2);
    }

    /**
     * The active unscoped grants of a user: role id => code. The page's `rolesVersion` is ETag::ofSet over these ids.
     *
     * @return array<string, string>
     */
    public static function heldRoles(string $userId): array
    {
        /** @var array<string, string> $held */
        $held = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('user_roles.user_id', $userId)->whereNull('user_roles.revoked_at')->whereNull('user_roles.scope_type')
            ->pluck('roles.code', 'user_roles.role_id')->mapWithKeys(fn (mixed $code, mixed $id): array => [(string) $id => (string) $code])->all();

        return $held;
    }

    /**
     * The staff roles of the request, by code.
     *
     * @param  list<string>  $codes
     * @return array<string, Role>
     */
    private function roles(array $codes): array
    {
        $found = Role::query()->whereIn('code', $codes)->get()->keyBy('code');
        $roles = [];
        foreach ($codes as $code) {
            $role = $found->get($code) ?? throw new AccessProblem('unknown_role', 422, 'roles');
            if ($role->account_kind === 'patient') {
                throw new AccessProblem('role_managed_by_accounts', 403, 'roles');
            }
            if ($role->account_kind !== 'staff' || ! $role->has_login) {
                throw new AccessProblem('role_not_staff', 422, 'roles');
            }
            $roles[$code] = $role;
        }

        return $roles;
    }
}
