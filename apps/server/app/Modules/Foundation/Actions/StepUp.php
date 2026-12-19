<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\SecondStepResult;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

/**
 * "Confirm it is you" (plan-WP-07 decision 25): the second step again (VerifySecondStep: the enrolled method, the
 * same durable lock), then `device_sessions.step_up_at` = now on the device session the person acts on, which keeps
 * step-up fresh for `sessions.step_up_minutes` (StepUpGateImpl). A web step-up also regenerates the session id (one
 * of the three classes allowed to, R10). The device session must be the person's own and live.
 */
final class StepUp
{
    public function __construct(
        private readonly Clock $clock,
        private readonly VerifySecondStep $secondStep,
        private readonly SecondStepLock $lock,
    ) {}

    /** @throws AuthProblem token_revoked when the device session is not the person's live one, then VerifySecondStep's problems */
    public function handle(
        User $user,
        string $deviceSessionId,
        ?string $pin = null,
        ?string $code = null,
        ?string $recoveryCode = null,
        ?Session $session = null,
    ): SecondStepResult {
        $live = DB::table('device_sessions')->where('id', $deviceSessionId)->where('user_id', $user->id)
            ->whereNull('revoked_at')->whereNull('ended_at')->exists();
        if (! $live) {
            throw AuthProblem::deviceRevoked();
        }

        $result = $this->secondStep->handle($user, $pin, $code, $recoveryCode);

        $now = $this->lock->time($this->clock->now());
        $updated = DB::update('UPDATE device_sessions SET step_up_at = ?, updated_at = ?
            WHERE id = ? AND user_id = ? AND revoked_at IS NULL AND ended_at IS NULL', [$now, $now, $deviceSessionId, $user->id]);
        if ($updated !== 1) {
            throw AuthProblem::deviceRevoked();
        }

        $session?->regenerate();

        return $result;
    }
}
