<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\DeviceSessionRevoker;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\SecurityNotices;
use App\Modules\Foundation\Support\TwoStepRoles;
use Illuminate\Support\Facades\DB;

/**
 * Account lock by staff (plan-WP-07 decision 30, R16), and the owner's freeze link (decision 38, R12):
 * - OPS may lock patient-side (patient kind) and partner accounts only; ADM may lock any account; an account the actor
 *   may not lock is 404 `not_found`, exactly like a missing one (the actor learns nothing about staff accounts);
 * - never oneself (403 `cannot_lock_self`), never the last active ADM (409 `last_admin`);
 * - in one transaction under the target's row lock: `users.status = locked`, every device session revoked (their
 *   tokens deleted at once, R2), the `account_locked` event, the audit row with the written reason and the notice.
 * The route carries `can:foundation.users.lock` (OPS R, ADM R); the reason is required by the Form Request.
 */
final class LockAccount
{
    public function __construct(
        private readonly TwoStepRoles $roles,
        private readonly SecondStepLock $lock,
        private readonly DeviceSessionRevoker $revoker,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws AuthProblem not_found, cannot_lock_self, last_admin */
    public function handle(User $actor, string $targetId, string $reason): User
    {
        $target = User::query()->find($targetId);
        if (! $target instanceof User || ! $this->mayLock($actor, $target)) {
            throw new AuthProblem('not_found', 404);
        }
        if ($target->id === $actor->id) {
            throw new AuthProblem('cannot_lock_self', 403);
        }

        $problem = $this->lock->run(function () use ($actor, $target, $reason): ?AuthProblem {
            // Two admins locking each other at once must never leave none: locking an admin first takes the row
            // locks of every admin in id order, so the second lock waits and then counts the first one's result.
            if (in_array('ADM', $this->roles->activeCodes($target->id), true)) {
                foreach ($this->adminIds() as $adminId) {
                    $this->lock->lockUser($adminId);
                }
            }
            $this->lock->lockUser($target->id);
            if (in_array('ADM', $this->roles->activeCodes($target->id), true) && $this->otherActiveAdmins($target->id) === 0) {
                $this->lock->refuse(new AuthProblem('last_admin', 409));
            }

            return $this->lockNow($target, $reason, $actor->id, 'account.locked');
        });
        if ($problem instanceof AuthProblem) {
            throw $problem;
        }

        return $target->refresh();
    }

    /**
     * The owner's "this was not me" link after a phone move (decision 38, R12): the account is frozen the same way,
     * and the audit row stands as the ops task until WP-15's support queue exists.
     */
    public function byOwnerLink(string $userId): void
    {
        $target = User::query()->findOrFail($userId);
        DB::transaction(function () use ($target): void {
            $this->lock->lockUser($target->id);
            $this->lockNow($target, 'Frozen by the owner from the phone change link', null, 'account.frozen_by_link');
            $this->audit->audit('support.task_queued', $target, after: ['task' => 'phone_change_not_me']);
        }, 2);
    }

    /** Who the actor may lock (R16): ADM anyone; OPS patient-side and partner accounts; nobody else. */
    public function mayLock(User $actor, User $target): bool
    {
        $codes = $this->roles->activeCodes($actor->id);
        if (in_array('ADM', $codes, true)) {
            return true;
        }

        return in_array('OPS', $codes, true) && in_array($target->account_kind, ['patient', 'partner'], true);
    }

    private function lockNow(User $target, string $reason, ?string $by, string $action): null
    {
        $before = (string) DB::table('users')->where('id', $target->id)->value('status');
        DB::update("UPDATE users SET status = 'locked', updated_at = now() WHERE id = ?", [$target->id]);
        $revoked = $this->revoker->revokeAll($target->id, null, $by);
        $this->lock->event($target->id, 'account_locked', null);
        $this->audit->audit($action, $target, ['status' => $before], ['status' => 'locked', 'devices_signed_out_count' => count($revoked)], $reason);
        SecurityNotices::sendAfterCommit($target, 'security.account_locked');

        return null;
    }

    /** @return list<string> every user holding an active ADM role, in id order (the one lock order) */
    private function adminIds(): array
    {
        /** @var list<string> $ids */
        $ids = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('roles.code', 'ADM')->whereNull('user_roles.revoked_at')
            ->distinct()->orderBy('user_roles.user_id')->pluck('user_roles.user_id')
            ->map(fn (mixed $id): string => (string) $id)->all();

        return $ids;
    }

    private function otherActiveAdmins(string $exceptUserId): int
    {
        return DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->join('users', 'users.id', '=', 'user_roles.user_id')
            ->where('roles.code', 'ADM')->whereNull('user_roles.revoked_at')
            ->where('users.status', 'active')->where('users.id', '<>', $exceptUserId)
            ->distinct()->count('users.id');
    }
}
