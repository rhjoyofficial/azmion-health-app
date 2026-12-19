<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\RecoveryCodes;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\SecondStepResult;
use App\Modules\Foundation\Support\SecurityNotices;
use App\Modules\Foundation\Support\TotpService;
use Illuminate\Support\Facades\DB;

/**
 * The second step follows the enrolled method (plan-WP-07 R6): method `pin` (patients, and staff by default) takes
 * the PIN only; method `totp` takes an authenticator code or a recovery code, and a PIN gets 422
 * `use_authenticator` (the PIN stays the phone app lock, never a sign-in factor of a TOTP user). Every check runs
 * under the durable lock (SecondStepLock); a failure commits before the error (R5). The PIN counts under
 * `second_step`, authenticator and recovery codes under `two_factor` (R18).
 *
 * A recovery code is removed under the `user_two_factor` row lock (no-op UPDATE first), so it works once
 * (decision 14); its use sends `security.recovery_code_used` and the result tells the page to show the "set up your
 * authenticator again" banner. Used by sign-in (group C), StepUp and DisableTwoStep.
 */
final class VerifySecondStep
{
    public function __construct(
        private readonly Clock $clock,
        private readonly VerifyPin $verifyPin,
        private readonly TotpService $totp,
        private readonly SecondStepLock $lock,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws AuthProblem use_authenticator, use_pin, pin_invalid, totp_invalid, recovery_invalid, pin_locked, ask_admin, pin_reset_required */
    public function handle(User $user, ?string $pin = null, ?string $code = null, ?string $recoveryCode = null): SecondStepResult
    {
        $method = UserTwoFactor::query()->where('user_id', $user->id)->value('method') ?? 'pin';

        if ($method === 'pin') {
            if ($pin === null) {
                throw AuthProblem::usePin();
            }
            $this->verifyPin->handle($user, $pin);

            return new SecondStepResult(SecondStepLock::PIN);
        }

        if ($code !== null) {
            $this->checkTotp($user, $code);

            return new SecondStepResult(SecondStepLock::TOTP);
        }
        if ($recoveryCode !== null) {
            return new SecondStepResult(SecondStepLock::RECOVERY, $this->useRecoveryCode($user, $recoveryCode));
        }

        throw $pin !== null ? AuthProblem::useAuthenticator() : AuthProblem::totpInvalid();
    }

    private function checkTotp(User $user, string $code): void
    {
        $problem = $this->lock->run(function () use ($user, $code): ?AuthProblem {
            $refusal = $this->lock->refusal($this->lock->lockUser($user->id));
            if ($refusal !== null) {
                $this->lock->refuse($refusal);
            }

            $twoFactor = UserTwoFactor::query()->where('user_id', $user->id)->firstOrFail();
            $secret = $twoFactor->secret_enc;
            $step = is_string($secret) ? $this->totp->verify($secret, $code, $twoFactor->totp_last_step) : false;
            if ($step === false || ! $this->totp->claimStep($twoFactor->id, $step, $this->lock->time($this->clock->now()))) {
                $this->lock->recordFailure($user, SecondStepLock::TOTP);

                return AuthProblem::totpInvalid();
            }
            $this->lock->recordSuccess($user, SecondStepLock::TOTP);

            return null;
        });

        if ($problem instanceof AuthProblem) {
            throw $problem;
        }
    }

    /** @return int the codes left */
    private function useRecoveryCode(User $user, string $typed): int
    {
        $outcome = $this->lock->run(function () use ($user, $typed): int|AuthProblem {
            $refusal = $this->lock->refusal($this->lock->lockUser($user->id));
            if ($refusal !== null) {
                $this->lock->refuse($refusal);
            }

            $id = (string) UserTwoFactor::query()->where('user_id', $user->id)->valueOrFail('id');
            DB::update('UPDATE user_two_factor SET id = id WHERE id = ?', [$id]);
            $twoFactor = UserTwoFactor::query()->findOrFail($id);
            $stored = $twoFactor->recovery_codes_enc;

            $left = RecoveryCodes::consume(is_string($stored) ? $stored : null, $user->id, $typed);
            if ($left === null) {
                $this->lock->recordFailure($user, SecondStepLock::RECOVERY);

                return AuthProblem::recoveryInvalid();
            }

            $now = $this->clock->now();
            $twoFactor->forceFill(['recovery_codes_enc' => $left, 'last_used_at' => $now])->save();
            $this->lock->recordSuccess($user, SecondStepLock::RECOVERY);
            $remaining = RecoveryCodes::remaining($left);
            $this->audit->audit('two_factor.recovery_code_used', $twoFactor, after: ['recovery_codes_left' => $remaining]);
            SecurityNotices::sendAfterCommit($user, 'security.recovery_code_used');

            return $remaining;
        });

        if ($outcome instanceof AuthProblem) {
            throw $outcome;
        }

        return $outcome;
    }
}
