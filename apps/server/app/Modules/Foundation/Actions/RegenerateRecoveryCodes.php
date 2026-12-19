<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StepUpGate;
use App\Models\User;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\RecoveryCodes;
use App\Modules\Foundation\Support\SecondStepLock;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * New recovery codes for an authenticator user (plan-WP-07 decision 14): only with a fresh step-up (checked here as
 * well as by the route's `step_up` middleware). The old codes stop working at once (the whole list is replaced
 * under the `user_two_factor` row lock). Returns the 8 new codes to show once.
 */
final class RegenerateRecoveryCodes
{
    public function __construct(
        private readonly StepUpGate $stepUp,
        private readonly SecondStepLock $lock,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return list<string>
     *
     * @throws AuthProblem step_up_required
     */
    public function handle(User $user): array
    {
        if (! $this->stepUp->isFresh()) {
            throw AuthProblem::stepUpRequired();
        }

        return DB::transaction(function () use ($user): array {
            $this->lock->lockUser($user->id);
            $id = UserTwoFactor::query()->where('user_id', $user->id)->where('method', 'totp')->value('id');
            if (! is_string($id)) {
                throw new LogicException('Only an authenticator user has recovery codes.');
            }
            DB::update('UPDATE user_two_factor SET id = id WHERE id = ?', [$id]);
            $twoFactor = UserTwoFactor::query()->findOrFail($id);

            $codes = RecoveryCodes::generate($user->id);
            $twoFactor->forceFill(['recovery_codes_enc' => $codes['stored']])->save();
            $this->audit->audit('two_factor.recovery_codes_regenerated', $twoFactor,
                after: ['recovery_codes_enc' => AuditLogger::CHANGED, 'recovery_codes_left' => RecoveryCodes::COUNT]);

            return $codes['plain'];
        }, 2);
    }
}
