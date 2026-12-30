<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\SentInvitations;
use App\Models\User;
use App\Modules\Foundation\Events\AccountFrozenByOwner;
use App\Modules\Foundation\Support\ActiveAdmins;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\DeviceSessionRevoker;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\SecurityNotices;
use App\Modules\Foundation\Support\TwoStepRoles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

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
        private readonly ActiveAdmins $admins,
        private readonly DeviceSessionRevoker $revoker,
        private readonly AuditLogger $audit,
        private readonly ConsumeTicket $tickets,
        private readonly SentInvitations $invitations,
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
                $this->admins->lockAll();
            }
            $this->lock->lockUser($target->id);
            if (in_array('ADM', $this->roles->activeCodes($target->id), true) && $this->admins->othersThan($target->id) === 0) {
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
     * and the office gets a task on its list (AccountFrozenByOwner, Support); the audit row says it in the history of the account.
     *
     * Owner decision of 17 Dec 2026 (B-N9): the link ALWAYS freezes, also the only active admin. The `last_admin`
     * rule above is for staff locking staff; here the owner says the account is in the wrong hands, and an open
     * stolen admin account is worse than no admin for a while. In every case: the account is locked, every session
     * and token ended, every ticket still open that acts on the account spent (lockNow), the admins that are left told
     * (`security.account_frozen_by_link`). When no active admin is left the audit row `account.last_admin_frozen`
     * and a CRITICAL log line are written: a server operator brings an admin back (runbook, WP-25).
     */
    public function byOwnerLink(string $userId): void
    {
        $target = User::query()->findOrFail($userId);
        DB::transaction(function () use ($target): void {
            // As in handle(): the row locks of every admin first, so the count below is true under a race.
            $admin = in_array('ADM', $this->roles->activeCodes($target->id), true);
            if ($admin) {
                $this->admins->lockAll();
            }
            $this->lock->lockUser($target->id);
            $this->lockNow($target, 'Frozen by the owner from the phone change link', null, 'account.frozen_by_link');
            $this->audit->audit('support.task_queued', $target, after: ['task' => 'phone_change_not_me']);
            AccountFrozenByOwner::dispatch($target->id);
            SecurityNotices::sendToAdminsAfterCommit('security.account_frozen_by_link');

            if ($admin && $this->admins->othersThan($target->id) === 0) {
                // Its own action, because audit values are stored hashed: the action and the reason are what a reader sees.
                $this->audit->audit('account.last_admin_frozen', $target, reason: 'No active admin is left. A server operator must bring an admin back (runbook: locked last admin).');
                $id = $target->id;
                DB::afterCommit(static fn () => Log::critical('The last active admin account was frozen by its owner link: no admin can sign in. '
                    .'A server operator must bring an admin back (runbook: locked last admin).', ['user_id' => $id]));
            }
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
        // `closed_at` stays as it is: an account that waits for its deletion is still that after the unlock (CR-28).
        $before = (string) DB::table('users')->where('id', $target->id)->value('status');
        DB::update("UPDATE users SET status = 'locked', updated_at = now() WHERE id = ?", [$target->id]);
        // Every open ticket that acts on the account is spent with the lock (round 5 follow-up): a forgot-PIN or sign-in
        // ticket won before it must not act after it, nor after an unlock. The freeze link stays (ConsumeTicket::voidAll).
        // The tickets before the device rows: the lock order of ConfirmPhoneChange.
        $this->tickets->voidAll($target->id);
        // And every invitation it has sent: one from a stolen phone must not wait for the unlock (WP-08 review RW8AF, F1).
        $this->invitations->endAll($target->id, SentInvitations::ACCOUNT_LOCKED);
        $revoked = $this->revoker->revokeAll($target->id, null, $by);
        $this->lock->event($target->id, 'account_locked', null);
        $this->audit->audit($action, $target, ['status' => $before], ['status' => 'locked', 'devices_signed_out_count' => count($revoked)], $reason);
        SecurityNotices::sendAfterCommit($target, 'security.account_locked');

        return null;
    }
}
