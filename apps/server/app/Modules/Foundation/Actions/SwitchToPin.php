<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StepUpGate;
use App\Models\User;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\SecondStepLock;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Back from the authenticator to the PIN second step (plan-WP-07 decision 13, R6): needs a fresh step-up AND the
 * current second step typed on that screen (an authenticator or recovery code). The secret and the recovery codes
 * are dropped; the account keeps its PIN (every staff and doctor account has one, decision 15).
 */
final class SwitchToPin
{
    public function __construct(
        private readonly StepUpGate $stepUp,
        private readonly VerifySecondStep $secondStep,
        private readonly SecondStepLock $lock,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws AuthProblem step_up_required, then VerifySecondStep's problems */
    public function handle(User $user, ?string $code = null, ?string $recoveryCode = null): void
    {
        if (! $this->stepUp->isFresh()) {
            throw AuthProblem::stepUpRequired();
        }
        $this->secondStep->handle($user, code: $code, recoveryCode: $recoveryCode);

        DB::transaction(function () use ($user): void {
            $this->lock->lockUser($user->id);
            if (DB::table('users')->where('id', $user->id)->value('pin_hash') === null) {
                throw new LogicException('SwitchToPin: the account has no PIN to switch to.');
            }
            $twoFactor = UserTwoFactor::query()->where('user_id', $user->id)->where('method', 'totp')->firstOrFail();
            $twoFactor->forceFill(['method' => 'pin', 'secret_enc' => null, 'pending_secret_enc' => null, 'recovery_codes_enc' => null])->save();
            $this->audit->audit('two_factor.switched_to_pin', $twoFactor, ['method' => 'totp'],
                ['method' => 'pin', 'secret_enc' => AuditLogger::CHANGED, 'recovery_codes_enc' => AuditLogger::CHANGED]);
        }, 2);
    }
}
