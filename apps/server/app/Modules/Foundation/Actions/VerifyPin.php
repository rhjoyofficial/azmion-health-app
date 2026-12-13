<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Models\User;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\PinHasher;
use App\Modules\Foundation\Support\SecondStepLock;

/**
 * Checks a PIN under the durable lock (plan-WP-07 decision 12 as amended by R5 and R26): the user row is locked by a
 * no-op UPDATE first, a locked or reset-required account is refused before the PIN is even hashed, a wrong PIN
 * writes `pin_failed` (and the lock at `pin.max_attempts`, the forced reset at `pin.daily_lock_attempts` in 24 hours)
 * in a transaction that commits, and only then is the error thrown. A right PIN writes `pin_ok`, from which the
 * short-lock count starts again. The route in front adds the `second_step` limiter (R18).
 */
final class VerifyPin
{
    public function __construct(
        private readonly PinHasher $hasher,
        private readonly SecondStepLock $lock,
    ) {}

    /** @throws AuthProblem pin_invalid (422), pin_locked (423, minutes left), pin_reset_required / ask_admin (423) */
    public function handle(User $user, string $pin): void
    {
        $problem = $this->lock->run(function () use ($user, $pin): ?AuthProblem {
            $refusal = $this->lock->refusal($this->lock->lockUser($user->id));
            if ($refusal !== null) {
                $this->lock->refuse($refusal);
            }

            $hash = $user->newQuery()->whereKey($user->id)->value('pin_hash');
            if (! $this->hasher->check($user->id, $pin, is_string($hash) ? $hash : null)) {
                $this->lock->recordFailure($user, SecondStepLock::PIN);

                return AuthProblem::pinInvalid();
            }

            $this->lock->recordSuccess($user, SecondStepLock::PIN);

            return null;
        });

        if ($problem instanceof AuthProblem) {
            throw $problem;
        }
    }
}
