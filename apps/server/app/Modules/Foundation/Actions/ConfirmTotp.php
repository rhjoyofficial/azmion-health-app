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
use App\Modules\Foundation\Support\SecurityNotices;
use App\Modules\Foundation\Support\TotpService;

/**
 * Confirms an authenticator enrolment with one right code (plan-WP-07 decision 13): google2fa `verifyKeyNewer` on the
 * Clock's time step, window 1, and the step claimed by the conditional UPDATE on `totp_last_step` (one code works
 * once). Then the pending secret becomes the secret, the method becomes `totp`, an open enrolment window is used up
 * (R7) and 8 recovery codes are made, returned once to show. A wrong code counts under the durable lock (two_factor
 * family, R18) and commits before the error (R5).
 */
final class ConfirmTotp
{
    public function __construct(
        private readonly Clock $clock,
        private readonly TotpService $totp,
        private readonly SecondStepLock $lock,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return list<string> the recovery codes, to show once
     *
     * @throws AuthProblem totp_invalid (no enrolment open, wrong or replayed code), pin_locked, ask_admin
     */
    public function handle(User $user, string $code): array
    {
        $outcome = $this->lock->run(function () use ($user, $code): array|AuthProblem {
            $refusal = $this->lock->refusal($this->lock->lockUser($user->id));
            if ($refusal !== null) {
                $this->lock->refuse($refusal);
            }

            $twoFactor = UserTwoFactor::query()->where('user_id', $user->id)->first();
            $pending = $twoFactor?->pending_secret_enc;
            if ($twoFactor === null || ! is_string($pending) || $pending === '') {
                $this->lock->refuse(AuthProblem::totpInvalid());
            }

            $now = $this->clock->now();
            $step = $this->totp->verify($pending, $code, $twoFactor->totp_last_step);
            if ($step === false || ! $this->totp->claimStep($twoFactor->id, $step, $this->lock->time($now))) {
                $this->lock->recordFailure($user, SecondStepLock::TOTP);

                return AuthProblem::totpInvalid();
            }
            $this->lock->recordSuccess($user, SecondStepLock::TOTP);

            $codes = RecoveryCodes::generate($user->id);
            $before = ['method' => $twoFactor->method];
            $twoFactor->refresh();
            $windowUsed = $twoFactor->enrol_until !== null;
            $twoFactor->forceFill([
                'secret_enc' => $pending,
                'pending_secret_enc' => null,
                'method' => 'totp',
                'confirmed_at' => $now,
                'recovery_codes_enc' => $codes['stored'],
                'enrol_until' => null,
                'enrol_opened_by' => null,
            ])->save();
            $this->audit->audit('two_factor.totp_confirmed', $twoFactor, $before, [
                'method' => 'totp', 'secret_enc' => AuditLogger::CHANGED, 'confirmed_at' => $now,
                'recovery_codes_left' => RecoveryCodes::COUNT,
            ]);
            if ($windowUsed) {
                // R7: every use of an admin-opened window is told to every active admin.
                SecurityNotices::sendToAdminsAfterCommit('security.enrol_window_used');
            }

            return $codes['plain'];
        });

        if ($outcome instanceof AuthProblem) {
            throw $outcome;
        }

        return $outcome;
    }
}
