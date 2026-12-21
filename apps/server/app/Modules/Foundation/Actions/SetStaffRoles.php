<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Models\StaffAccount;
use App\Modules\Foundation\Models\StaffApproval;
use App\Modules\Foundation\Support\AccessGuard;
use App\Modules\Foundation\Support\AccessProblem;
use App\Modules\Foundation\Support\ActiveAdmins;
use App\Modules\Foundation\Support\AdminGrantCooling;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Foundation\Support\SecondAdminApproval;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\SecurityNotices;
use App\Modules\Foundation\Support\StaffApprovals;
use App\Modules\Foundation\Support\StaffEnrolment;
use Illuminate\Auth\Access\AuthorizationException;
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
 * ADM from the last admin who can sign in (last_admin, 409, from RevokeRole). When ADM, or a role holding
 * foundation.roles.manage, is in play every admin row is locked first, in the order RevokeRole uses, so two such saves
 * wait for each other instead of deadlocking. One audit row naming the codes added and removed; an ADM grant tells
 * every admin.
 *
 * The owner's decision B (21 Dec 2026; verifier round 2, P2): a save that ADDS ADM or a role holding
 * foundation.roles.manage does not run at once while another usable admin exists besides the actor and the target
 * (ActiveAdmins::othersThan: active, ADM, enrolled; the target never approves its own grant). Decided under the locks;
 * nothing changes, and once the locks are let go a pending staff_approvals request (staff_roles_admin_grant) is opened
 * for the whole requested set: the codes, and in the payload hash the roles version just checked. handle() returns that
 * request. Only an active admin (StaffApprovals::isActiveAdmin) opens one: any other actor is refused there with 403
 * in the words of a role grant, nothing written (follow-up 3). Another admin approves it (DecideStaffApproval), which
 * calls handle() again as the requester with that admin's consent: the same checks and locks, then the requester must
 * still be an active admin (StaffApprovals::isActiveAdmin; a requester locked, or no longer ADM, since asking answers
 * 403 and the request stays pending, as their phone change or reset does; verifier round 3, R3-L1), then the roles
 * version is checked against the request (a role set changed since then answers approval_stale, 409, and changes
 * nothing) and the request is spent before the grants.
 * A company with one usable admin grants alone, as before, unless that admin lowered the count lately (item 8 of
 * decision B: they locked an admin, or took ADM away, within auth.admin_grant_cooldown_hours; 409 admin_grant_cooling,
 * nothing changes; AdminGrantCooling reads it from the append-only audit trail).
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
        private readonly StaffApprovals $approvals,
        private readonly AdminGrantCooling $cooling,
    ) {}

    /**
     * @param  array<array-key, string>  $codes
     * @return StaffApproval|null the pending request when the save waits for a second admin (decision B), else null
     *
     * @throws AccessProblem|AuthProblem|AuthorizationException|StaleWrite
     */
    public function handle(User $actor, User $target, array $codes, ?string $rolesVersion, string $reason, ?SecondAdminApproval $approval = null): ?StaffApproval
    {
        // On an approval the actor is the requester: one whose ADM was revoked since asking no longer holds the
        // permission, and is answered in the words of a role grant, as a locked one is under the locks (follow-up 1,
        // R3C-L1). The normal path keeps its permission sentence.
        $reason = $this->guard->check($actor, PermissionKeys::ROLES_MANAGE, $reason,
            refusal: $approval === null ? null : 'admin_access.forbidden.admin_grant_needs_active_admin');
        $this->guard->staffTarget($target);
        if ($target->account_kind !== 'staff') {
            // A partner account: its users and their roles come with the partner (WP-22), never a staff role here.
            throw new AccessProblem('role_managed_by_partners', 403, 'roles');
        }
        if ($actor->id === $target->id) {
            throw new AccessProblem('cannot_change_own_roles', 403, 'roles');
        }
        $codes = array_values(array_unique($codes));
        sort($codes, SORT_STRING);
        $roles = $this->roles($codes);
        $power = self::adminPower($roles);
        $this->checkApprover($actor, $target, $approval);

        $waitsAt = DB::transaction(function () use ($actor, $target, $codes, $roles, $power, $rolesVersion, $reason, $approval): ?string {
            if ($power !== [] || DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
                ->where('user_roles.user_id', $target->id)->where('roles.code', 'ADM')->whereNull('user_roles.revoked_at')->exists()) {
                $this->admins->lockAll();
            }
            $this->lock->lockUser($target->id);
            if ($approval !== null && ! $this->approvals->isActiveAdmin($actor->id)) {
                // On an approval the requester is the actor: a requester locked, or no longer ADM, since asking gets no
                // grant on their word, as their phone change or reset is refused (verifier round 3, R3-L1). Before any
                // write, so the request stays pending as it was.
                throw new AuthorizationException(Words::get('admin_access.forbidden.admin_grant_needs_active_admin'));
            }

            $held = self::heldRoles($target->id);
            $version = ETag::ofSet(self::SET, array_keys($held));
            if ($approval !== null) {
                // The second admin approves the set as it was asked: a role set changed since then no longer matches.
                if (! $this->approvals->bindsPayload($approval, StaffApprovals::rolesGrantPayload($target->id, $version, $codes))) {
                    throw new AccessProblem('approval_stale', 409);
                }
            } elseif (! ETag::matches($rolesVersion, $version)) {
                throw new StaleWrite;
            }
            $heldCodes = array_values($held);
            $added = array_values(array_diff($codes, $heldCodes));
            $removed = array_values(array_diff($heldCodes, $codes));
            sort($added, SORT_STRING);
            sort($removed, SORT_STRING);
            if ($added === [] && $removed === []) {
                return null;
            }
            foreach ($added as $code) {
                if ($this->enrolment->roleNeedsEnrolment($roles[$code]->id, $code) && ! $this->enrolment->isEnrolled($target->id)) {
                    throw new AccessProblem('second_step_not_enrolled', 422, 'roles');
                }
            }
            if ($approval === null && array_intersect($added, $power) !== []) {
                if ($this->admins->othersThan($actor->id, $target->id) > 0) {
                    // The approval runs this save as the requester, who must be an active admin then (above): one who is
                    // not now (a holder of foundation.roles.manage without ADM, possible only by SQL) opens no request
                    // that can never be approved; refused in the same words, before any write (follow-up 3).
                    if (! $this->approvals->isActiveAdmin($actor->id)) {
                        throw new AuthorizationException(Words::get('admin_access.forbidden.admin_grant_needs_active_admin'));
                    }

                    // Decision B: admin power waits for another admin. Nothing changes here; the request is opened after commit.
                    return $version;
                }
                // The sole usable admin grants alone, unless they made themselves the only one lately (item 8).
                if ($this->cooling->loweredLately($actor->id)) {
                    throw new AccessProblem('admin_grant_cooling', 409, 'roles');
                }
            }
            if ($approval !== null) {
                $this->approvals->spend($approval, StaffApproval::ROLES_ADMIN_GRANT, $actor, $target, StaffApprovals::rolesGrantPayload($target->id, $version, $codes));
            }

            $account = User::query()->findOrFail($target->id);
            foreach ($removed as $code) {
                $this->revoke->handle($account, $code);
            }
            foreach ($added as $code) {
                $this->grant->handle($account, $code, $actor);
            }
            $this->audit->audit('staff.roles_changed', StaffAccount::subject($target->id), ['roles' => $heldCodes],
                ['added' => $added, 'removed' => $removed] + ($approval === null ? [] : ['approved_by_id' => $approval->approver->id]), $reason);
            if (in_array('ADM', $added, true)) {
                SecurityNotices::sendToAdminsAfterCommit('security.admin_role_granted');
            }

            return null;
        }, 2);

        if ($waitsAt === null) {
            return null;
        }

        return $this->approvals->open($actor, $target, StaffApproval::ROLES_ADMIN_GRANT,
            StaffApprovals::rolesGrantPayload($target->id, $waitsAt, $codes), null, $reason, $codes);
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
     * The codes among $roles that carry admin power (decision 36): ADM, and any role holding foundation.roles.manage.
     * One query, whatever the number of roles.
     *
     * @param  array<string, Role>  $roles  code => role
     * @return list<string>
     */
    public static function adminPower(array $roles): array
    {
        $ids = array_map(fn (Role $role): string => (string) $role->id, $roles);
        $managing = $ids === [] ? [] : DB::table('role_permissions')->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->whereIn('role_permissions.role_id', array_values($ids))->where('permissions.key', PermissionKeys::ROLES_MANAGE)
            ->pluck('role_permissions.role_id')->map(fn (mixed $id): string => (string) $id)->all();

        return array_values(array_filter(array_map('strval', array_keys($roles)),
            fn (string $code): bool => $code === 'ADM' || in_array($ids[$code], $managing, true)));
    }

    /**
     * A consent is for a role grant, from another active admin: never the requester, never the target.
     *
     * @throws AccessProblem
     */
    private function checkApprover(User $actor, User $target, ?SecondAdminApproval $approval): void
    {
        if ($approval === null) {
            return;
        }
        if ($approval->action !== StaffApproval::ROLES_ADMIN_GRANT || in_array($approval->approver->id, [$actor->id, $target->id], true)
            || ! $this->approvals->isActiveAdmin($approval->approver->id)) {
            throw new AccessProblem('approver_required', 403);
        }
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
