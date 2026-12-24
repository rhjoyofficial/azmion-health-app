<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Auth\Contracts\StepUpGate;
use App\Models\User;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\NotSelfRule;
use App\Modules\Foundation\Support\AuthProblem;

/**
 * What every write of a price by staff asks besides the key on its route (plan-WP-11 decisions 21 and 26): the person
 * confirmed a moment ago that it is them, and it is not their own price.
 */
final class FeeDeskGuard
{
    public function __construct(private readonly StepUpGate $stepUp, private readonly NotSelfRule $notSelf) {}

    /** @throws AuthProblem step_up_required */
    public function assertFresh(): void
    {
        if (! $this->stepUp->isFresh()) {
            throw AuthProblem::stepUpRequired();
        }
    }

    /** @throws DoctorProblem 403 `own_record` */
    public function assertNotOwn(User $actor, string $doctorId): void
    {
        $this->notSelf->assertNotSelf($actor, $doctorId);
    }
}
