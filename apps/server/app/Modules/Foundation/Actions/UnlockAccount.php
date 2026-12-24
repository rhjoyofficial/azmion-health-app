<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\SentInvitations;
use App\Models\User;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\TwoStepRoles;

/**
 * The lock reversed (plan-WP-07 decision 30): ADM only, with a written reason, never on oneself; a locked account
 * becomes active again (its devices stay signed out: the person signs in afresh, with a new code; every ticket still
 * open is spent). An account that was switched off before the lock (`closed_at`, CR-28) becomes closed again: a lock and its
 * unlock never bring back an account whose deletion waits; only its owner does, at the sign-in. Anything else is 404 `not_found`.
 */
final class UnlockAccount
{
    public function __construct(
        private readonly TwoStepRoles $roles,
        private readonly SecondStepLock $lock,
        private readonly AuditLogger $audit,
        private readonly ConsumeTicket $tickets,
        private readonly SentInvitations $invitations,
    ) {}

    /** @throws AuthProblem not_found */
    public function handle(User $actor, string $targetId, string $reason): User
    {
        $target = User::query()->find($targetId);
        if (! $target instanceof User || $target->id === $actor->id || ! in_array('ADM', $this->roles->activeCodes($actor->id), true)) {
            throw new AuthProblem('not_found', 404);
        }

        $problem = $this->lock->run(function () use ($target, $reason): ?AuthProblem {
            $this->lock->lockUser($target->id);
            // A lock that marks the number the account has left (its owner link, or an admin who found it by that number): the
            // mark goes with the lock, and whoever comes in next needs a new PIN (plan-WP-08 decision 37).
            $marked = $target->newQuery()->whereKey($target->id)->whereNotNull('frozen_phone_hash')->exists();
            $newPin = $marked ? ['pin_reset_required' => true] : [];
            $status = $target->newQuery()->whereKey($target->id)->whereNotNull('closed_at')->exists() ? 'closed' : 'active';
            $updated = $target->newQuery()->whereKey($target->id)->where('status', 'locked')->update(['status' => $status, 'frozen_phone_hash' => null] + $newPin);
            if ($updated !== 1) {
                $this->lock->refuse(new AuthProblem('not_found', 404));
            }
            // The lock spent the account's open tickets; one the code step stored in the instant after it committed was
            // not spent, so the unlock spends them again (all but the freeze link): no ticket won before the unlock acts
            // after it (round 5 follow-up 2).
            $this->tickets->voidAll($target->id);
            // The same for an invitation whose send committed in that instant (WP-08 review RW8AF, F1).
            $this->invitations->endAll($target->id, SentInvitations::ACCOUNT_LOCKED);
            $this->audit->audit('account.unlocked', $target, ['status' => 'locked'], ['status' => $status] + $newPin, $reason);

            return null;
        });
        if ($problem instanceof AuthProblem) {
            throw $problem;
        }

        return $target->refresh();
    }
}
