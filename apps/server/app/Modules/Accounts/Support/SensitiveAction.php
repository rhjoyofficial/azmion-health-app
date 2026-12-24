<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\PinResetCooloff;

/**
 * The guard every Action on the step-up list of plan-WP-08 decision 46 calls itself (the route's `step_up` middleware
 * is only the early answer; one PUT may narrow or widen, so the Action decides). A fresh step-up first (403
 * step_up_required), then the PIN-reset cool-off (409 cooloff_active with the minutes left): a SIM-swap attacker who
 * reset the PIN cannot link himself as caregiver, invite himself, widen a share or take the data (C-16). Staff have no
 * PIN reset by SMS, so for them the cool-off never runs.
 */
final class SensitiveAction
{
    public function __construct(
        private readonly StepUpGate $stepUp,
        private readonly PinResetCooloff $cooloff,
        private readonly Clock $clock,
    ) {}

    /** @throws AuthProblem step_up_required (403) or cooloff_active (409, minutes left) */
    public function check(User $actor): void
    {
        if (! $this->stepUp->isFresh()) {
            throw AuthProblem::stepUpRequired();
        }
        $endsAt = $this->cooloff->endsAt($actor);
        if ($endsAt !== null && $endsAt->greaterThan($this->clock->now())) {
            $seconds = $endsAt->getTimestamp() - $this->clock->now()->getTimestamp();

            throw new AuthProblem('cooloff_active', 409, max(1, intdiv($seconds + 59, 60)));
        }
    }
}
