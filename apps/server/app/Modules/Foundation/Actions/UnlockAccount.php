<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\TwoStepRoles;

/**
 * The lock reversed (plan-WP-07 decision 30): ADM only, with a written reason, never on oneself; a locked account
 * becomes active again (its devices stay signed out: the person signs in afresh). Anything else is 404 `not_found`.
 */
final class UnlockAccount
{
    public function __construct(
        private readonly TwoStepRoles $roles,
        private readonly SecondStepLock $lock,
        private readonly AuditLogger $audit,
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
            $updated = $target->newQuery()->whereKey($target->id)->where('status', 'locked')->update(['status' => 'active']);
            if ($updated !== 1) {
                $this->lock->refuse(new AuthProblem('not_found', 404));
            }
            $this->audit->audit('account.unlocked', $target, ['status' => 'locked'], ['status' => 'active'], $reason);

            return null;
        });
        if ($problem instanceof AuthProblem) {
            throw $problem;
        }

        return $target->refresh();
    }
}
