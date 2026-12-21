<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Database\Casts\Bytea;
use App\Core\Phone\BdPhone;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Models\StaffApproval;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The real second admin approval of a guarded change to an admin account (WP-09 security review 19 Dec, departure
 * FIX-1; table staff_approvals). Replaces the approver id a request used to name: the named admin never consented,
 * so one admin could change another admin's number, or reset their second step, alone.
 *
 * - open(): the first admin's request writes a pending row (the change bound by payload_hash), an audit row and a
 *   notice to every other active admin. Nothing on the account changes.
 * - spend(): inside the guarded Action's transaction, under the account lock, the pending row becomes `approved` by the
 *   second admin, only when it is still pending, not expired, for this action, account, requester and exact change,
 *   and, for a change to an admin account, the account still needs a second admin (holds or ever held ADM). The Action
 *   then makes the change in the same transaction.
 * - A role grant (the owner's decision B, 21 Dec 2026): SetStaffRoles opens the request itself when a roles save adds
 *   ADM or a role holding foundation.roles.manage while another usable admin exists, with the requested codes, and on
 *   approval checks the roles version bound in the payload (rolesGrantPayload) under its locks before it spends.
 * - refuse(), cancel(), expire(): the other ends, each with its audit row. An expired request is never approved.
 *
 * The life of a request is the setting auth.staff_approval_minutes (default 60).
 */
final class StaffApprovals
{
    public function __construct(
        private readonly Clock $clock,
        private readonly SettingsService $settings,
        private readonly TwoStepRoles $roles,
        private readonly AuditLogger $audit,
    ) {}

    /** What a second step reset binds: the action and the account (32 bytes). */
    public static function resetPayload(string $targetUserId): string
    {
        return hash('sha256', StaffApproval::SECOND_STEP_RESET."\x1f".strtolower($targetUserId), true);
    }

    /**
     * What a role grant binds (the owner's decision B): the action, the account, the roles version the requester saw
     * (ETag::ofSet 'staff_roles' of the active grants, so a role set changed since then no longer matches) and the
     * requested codes, sorted (32 bytes).
     *
     * @param  list<string>  $codes
     */
    public static function rolesGrantPayload(string $targetUserId, string $rolesVersion, array $codes): string
    {
        return hash('sha256', StaffApproval::ROLES_ADMIN_GRANT."\x1f".strtolower($targetUserId)."\x1f".$rolesVersion."\x1f".implode(',', $codes), true);
    }

    /**
     * May this account act as an admin: request a guarded change, approve one, reset a second step? An ACTIVE account
     * that holds an active ADM grant (a locked admin never asks and never approves). Also the "usable admin" of the
     * last-admin rule (ActiveAdmins::othersThan counts active accounts only).
     */
    public function isActiveAdmin(string $userId): bool
    {
        return $this->holdsAdm($userId)
            && DB::table('users')->where('id', $userId)->where('status', 'active')->exists();
    }

    /**
     * isActiveAdmin() of many accounts in ONE query, for the rows of the Waiting approvals page (no N+1; WP-09
     * follow-up 2): the ids among $userIds of ACTIVE accounts holding an active ADM grant (revoked_at null, any scope,
     * as TwoStepRoles::activeCodes reads it). The same rule as isActiveAdmin(); change both together. The active
     * grants come by user_roles_user_active_index.
     *
     * @param  list<string>  $userIds
     * @return list<string>
     */
    public function activeAdminsAmong(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return array_values(DB::table('users')->join('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->whereIn('users.id', array_values(array_unique($userIds)))->where('users.status', 'active')
            ->where('roles.code', 'ADM')->whereNull('user_roles.revoked_at')
            ->distinct()->pluck('users.id')->map(fn (mixed $id): string => (string) $id)->all());
    }

    /**
     * Does a change to this account wait for a second admin (plan-WP-09 decision 54: "a second ADM approves when the
     * target holds ADM", and the owner's decision A, 21 Dec 2026: also when it EVER held ADM)? The account has an ADM
     * grant, active or revoked, WHATEVER the account status. A locked or closed admin is still an admin, else one
     * admin locks another, changes the number alone and unlocks (verifier round 1, R1-H1). A former admin counts too,
     * else one admin removes ADM (decision 37 needs no second approver for roles), changes the number alone and gives
     * ADM back once the new holder enrolled (verifier round 1 part G, round 2 P1). The one place this question is
     * asked: every target check calls it. One query: roles by roles_code_unique, then user_roles by
     * user_roles_role_id_index (ADM grants are few); revoked rows count, so no partial index of active grants serves it.
     */
    public function needsSecondAdmin(string $targetUserId): bool
    {
        return DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('roles.code', 'ADM')->where('user_roles.user_id', $targetUserId)->exists();
    }

    /**
     * Holds an active ADM grant now (any account status). Not a target check (that is needsSecondAdmin):
     * ChangeStaffPhone asks it to decide whether every admin row is locked first, which only the last-admin rule
     * needs, and that rule counts only accounts holding ADM now (decision 36).
     */
    public function holdsAdm(string $userId): bool
    {
        return in_array('ADM', $this->roles->activeCodes($userId), true);
    }

    /**
     * Writes the pending request (the caller checked who may ask). One open request per account and action: an
     * expired one is closed first; a live one answers 409 approval_pending. A role grant carries the requested codes.
     *
     * @param  list<string>|null  $roleCodes
     *
     * @throws AccessProblem
     */
    public function open(User $requester, User $target, string $action, string $payloadHash, ?string $newPhone, string $reason, ?array $roleCodes = null): StaffApproval
    {
        try {
            return DB::transaction(function () use ($requester, $target, $action, $payloadHash, $newPhone, $reason, $roleCodes): StaffApproval {
                $now = $this->clock->now();
                $stale = StaffApproval::query()->where('target_user_id', $target->id)->where('action', $action)
                    ->where('status', 'pending')->where('expires_at', '<=', self::time($now))->lockForUpdate()->get();
                foreach ($stale as $old) {
                    $this->close($old, 'expired', null, $now);
                }

                $approval = new StaffApproval;
                $approval->forceFill([
                    'action' => $action, 'target_user_id' => $target->id, 'requested_by' => $requester->id,
                    'payload_hash' => $payloadHash, 'new_phone_enc' => $newPhone, 'role_codes' => $roleCodes, 'reason' => $reason, 'status' => 'pending',
                    'expires_at' => $now->addMinutes($this->settings->int('auth.staff_approval_minutes')),
                    'created_at' => $now, 'updated_at' => $now,
                ])->save();

                $this->audit->audit('staff_approval.requested', $approval, [], [
                    'action' => $action, 'status' => 'pending', 'target_user_id' => $target->id, 'requested_by' => $requester->id,
                    'expires_at' => $approval->expires_at->toIso8601ZuluString('microsecond'),
                    'new_phone_masked' => $newPhone === null ? null : BdPhone::mask($newPhone),
                ] + ($roleCodes === null ? [] : ['role_codes' => $roleCodes]), $reason);
                // A role grant has its own words: it is no change to an admin account (decision B).
                $notice = $action === StaffApproval::ROLES_ADMIN_GRANT ? 'security.admin_grant_requested' : 'security.staff_approval_requested';
                foreach (SecurityNotices::activeAdmins() as $admin) {
                    if ($admin->id !== $requester->id) {
                        SecurityNotices::sendAfterCommit($admin, $notice);
                    }
                }
                if ($action === StaffApproval::PHONE_CHANGE) {
                    // The account itself hears that a change of its number was asked (security review finding on FIX-1).
                    SecurityNotices::sendAfterCommit($target, 'security.staff_phone_change_requested');
                }

                return $approval;
            }, 2);
        } catch (QueryException $e) {
            if ($e->getCode() === '23505' && str_contains($e->getMessage(), 'staff_approvals_one_pending_unique')) {
                throw new AccessProblem('approval_pending', 409);
            }
            throw $e;
        }
    }

    /**
     * Spends the pending request for the change the Action is about to make. Call it inside the Action's
     * transaction, after the account lock; the change must follow in the same transaction.
     *
     * @throws AccessProblem
     */
    public function spend(SecondAdminApproval $consent, string $action, User $requester, User $target, string $payloadHash): void
    {
        $approver = $consent->approver;
        if ($consent->action !== $action || in_array($approver->id, [$requester->id, $target->id], true) || ! $this->isActiveAdmin($approver->id)) {
            throw new AccessProblem('approver_required', 403);
        }
        if ($action !== StaffApproval::ROLES_ADMIN_GRANT && ! $this->needsSecondAdmin($target->id)) {
            // A change to an admin account is only asked for an account that holds or held ADM, and the app never deletes
            // a grant row, so this should not happen; kept as a guard. An account whose ADM was revoked after the
            // request still needs a second admin (decision A), so its approval stays valid. A role grant is about an
            // account that may never have held ADM: its guard is the roles version in its payload (SetStaffRoles).
            throw new AccessProblem('approval_stale', 409);
        }

        $now = $this->clock->now();
        $spent = DB::table('staff_approvals')
            ->where('id', $consent->approvalId)->where('status', 'pending')->where('action', $action)
            ->where('target_user_id', $target->id)->where('requested_by', $requester->id)
            ->where('payload_hash', Bytea::literal($payloadHash))->where('expires_at', '>', self::time($now))
            ->update(['status' => 'approved', 'decided_by' => $approver->id, 'decided_at' => self::time($now), 'updated_at' => self::time($now)]);
        if ($spent !== 1) {
            throw new AccessProblem('approval_not_open', 409);
        }
        $consent->markSpent();

        $this->audit->audit('staff_approval.approved', $this->subject($consent->approvalId), ['status' => 'pending'], [
            'status' => 'approved', 'action' => $action, 'target_user_id' => $target->id, 'requested_by' => $requester->id,
            'decided_by' => $approver->id,
        ]);
    }

    /**
     * Does the request of $consent bind exactly this change (its payload hash)? SetStaffRoles asks it under its locks,
     * so a role set changed since the request answers approval_stale before anything is spent.
     */
    public function bindsPayload(SecondAdminApproval $consent, string $payloadHash): bool
    {
        return DB::table('staff_approvals')->where('id', $consent->approvalId)
            ->where('payload_hash', Bytea::literal($payloadHash))->exists();
    }

    /**
     * True when $consent is a phone change request this run has spent for $target, asked by $requester: the second
     * step reset that a phone change makes on the same path (plan-WP-09 decision 54) runs on that consent.
     */
    public function spentPhoneChange(SecondAdminApproval $consent, User $requester, User $target): bool
    {
        return $consent->isSpent() && $consent->action === StaffApproval::PHONE_CHANGE
            && DB::table('staff_approvals')->where('id', $consent->approvalId)->where('status', 'approved')
                ->where('action', StaffApproval::PHONE_CHANGE)->where('target_user_id', $target->id)
                ->where('requested_by', $requester->id)->where('decided_by', $consent->approver->id)->exists();
    }

    /** An approver typed another number than the one asked for: the attempt is recorded, the number is not. */
    public function recordPhoneMismatch(StaffApproval $approval, User $approver): void
    {
        $this->audit->audit('staff_approval.phone_mismatch', $approval, ['status' => $approval->status], [
            'status' => $approval->status, 'action' => $approval->action, 'target_user_id' => $approval->target_user_id,
            'requested_by' => $approval->requested_by, 'tried_by' => $approver->id,
        ]);
    }

    /** Closes a pending request as refused, cancelled or expired, with its audit row. The caller holds the row lock. */
    public function close(StaffApproval $approval, string $status, ?User $by, ?CarbonImmutable $now = null): void
    {
        $now ??= $this->clock->now();
        DB::table('staff_approvals')->where('id', $approval->id)->where('status', 'pending')->update([
            'status' => $status, 'decided_by' => $by?->id, 'decided_at' => self::time($now), 'updated_at' => self::time($now),
        ]);
        $this->audit->audit("staff_approval.{$status}", $approval, ['status' => 'pending'], [
            'status' => $status, 'action' => $approval->action, 'target_user_id' => $approval->target_user_id,
            'requested_by' => $approval->requested_by, 'decided_by' => $by?->id,
        ]);
    }

    /** Past its life (the setting at the time it was asked). */
    public function isExpired(StaffApproval $approval): bool
    {
        return ! $approval->expires_at->greaterThan($this->clock->now());
    }

    private function subject(string $approvalId): StaffApproval
    {
        return StaffApproval::query()->findOrFail($approvalId);
    }

    /** A time for SQL with its microseconds (the query builder would drop them, CLAUDE.md). */
    private static function time(CarbonImmutable $at): string
    {
        return $at->utc()->format('Y-m-d H:i:s.uP');
    }
}
