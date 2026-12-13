<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\SecurityNotices;
use App\Modules\Foundation\Support\TwoStepRoles;

/**
 * Turns two-step sign-in off (CR-05; plan-WP-07 decision 17 with R11 and R17). In order:
 * 1. every ACTIVE role the user holds is on `two_step.roles_may_disable` (a user with no active role may not):
 *    else 403 `two_step_required_by_role`, before anything is asked or counted;
 * 2. a fresh step-up (decision 25): else 403 `step_up_required`;
 * 3. the current second step typed on that screen (VerifySecondStep, the durable lock);
 * 4. under the user row lock (no-op UPDATE), the roles and the list are read again (`fresh()`), then `enabled` =
 *    false with when and why, `two_step_off`, the audit row and the notice. Retried once on a serialization failure.
 * The database backstop (migration 002040) refuses at COMMIT a login with two-step off that holds a role outside
 * PAT, FAD, DOC, DUT, whatever any code does.
 */
final class DisableTwoStep
{
    public function __construct(
        private readonly Clock $clock,
        private readonly StepUpGate $stepUp,
        private readonly TwoStepRoles $roles,
        private readonly VerifySecondStep $secondStep,
        private readonly SecondStepLock $lock,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws AuthProblem two_step_required_by_role, step_up_required, then VerifySecondStep's problems */
    public function handle(User $user, ?string $pin = null, ?string $code = null, ?string $recoveryCode = null): void
    {
        if (! $this->roles->mayDisable($this->roles->activeCodes($user->id))) {
            throw AuthProblem::twoStepRequiredByRole();
        }
        if (! $this->stepUp->isFresh()) {
            throw AuthProblem::stepUpRequired();
        }
        $this->secondStep->handle($user, $pin, $code, $recoveryCode);

        $problem = $this->lock->run(function () use ($user): ?AuthProblem {
            $this->lock->lockUser($user->id);
            if (! $this->roles->mayDisable($this->roles->activeCodes($user->id))) {
                $this->lock->refuse(AuthProblem::twoStepRequiredByRole());
            }

            $twoFactor = UserTwoFactor::query()->where('user_id', $user->id)->firstOrFail();
            if (! $twoFactor->enabled) {
                return null;
            }
            $now = $this->clock->now();
            $twoFactor->forceFill(['enabled' => false, 'disabled_at' => $now, 'disabled_reason' => 'user'])->save();
            $this->lock->event($user->id, 'two_step_off', null, $now);
            $this->audit->audit('two_factor.disabled', $twoFactor, ['enabled' => true], ['enabled' => false, 'disabled_reason' => 'user', 'disabled_at' => $now]);
            SecurityNotices::sendAfterCommit($user, 'security.two_step_off');

            return null;
        });

        if ($problem instanceof AuthProblem) {
            throw $problem;
        }
    }
}
