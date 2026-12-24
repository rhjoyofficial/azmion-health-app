<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Review;

use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Doctors\Enums\RecoveryStep;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\RecoveryPairRule;
use App\Modules\Doctors\Support\ReviewGuard;
use App\Modules\Foundation\Actions\ResetSecondStep;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\SecurityNotices;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * An admin resets the PIN and the second step of a doctor or an applicant (plan-WP-11 decisions 4 and 50): Foundation's
 * ResetSecondStep behind the rule of the two admins. The only way there for a doctor account.
 */
final class ResetDoctorSecondStep
{
    public function __construct(
        private readonly ReviewGuard $guard,
        private readonly RecoveryPairRule $pair,
        private readonly ResetSecondStep $reset,
    ) {}

    /**
     * @param  string|null  $expected  RecoveryPairRule::version of this step, as the page showed it
     * @return bool whether another admin changed the number just before
     *
     * @throws DoctorProblem|StaleWrite|AuthProblem|AuthorizationException|ModelNotFoundException
     */
    public function handle(User $actor, string $doctorId, string $reason, ?string $expected): bool
    {
        $this->guard->check($actor, RecoveryStep::SecondStep->key());
        $reason = ReviewGuard::reason($reason);

        return DB::transaction(function () use ($actor, $doctorId, $reason, $expected): bool {
            [$doctor, $isPaired] = $this->pair->open($actor, $doctorId, RecoveryStep::SecondStep, $expected);
            $account = User::query()->findOrFail($doctor->user_id);
            $this->reset->handle($actor, $account, $reason);
            $this->pair->close($actor, $doctor, RecoveryStep::SecondStep, $isPaired, $reason);
            // Every device of the doctor is signed out now: this one goes by SMS too.
            SecurityNotices::sendAfterCommit($account, 'security.own_second_step_reset', ['hours' => ResetSecondStep::ENROL_WINDOW_HOURS]);

            return $isPaired;
        }, 3);
    }
}
