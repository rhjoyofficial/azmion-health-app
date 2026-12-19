<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\SecurityNotices;
use Illuminate\Support\Facades\DB;

/**
 * Turns two-step sign-in back on (plan-WP-07 decision 18, FL-04 steps 4 and 5): the route has already checked a
 * fresh phone code (purpose `sign_in`); here the second step of the enrolled method (the PIN, or the authenticator code of a TOTP user) is checked under the durable lock, then `enabled` = true,
 * `two_step_on`, the audit row and the notice. Already on: nothing changes.
 */
final class EnableTwoStep
{
    public function __construct(
        private readonly VerifySecondStep $secondStep,
        private readonly SecondStepLock $lock,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws AuthProblem VerifySecondStep's problems (a TOTP user confirms with the authenticator code, R6) */
    public function handle(User $user, ?string $pin, ?string $totpCode = null): void
    {
        $this->secondStep->handle($user, $pin, $totpCode);

        DB::transaction(function () use ($user): void {
            $this->lock->lockUser($user->id);
            $twoFactor = UserTwoFactor::query()->firstOrNew(['user_id' => $user->id], ['method' => 'pin']);
            if ($twoFactor->exists && $twoFactor->enabled) {
                return;
            }
            $twoFactor->forceFill(['enabled' => true, 'disabled_at' => null, 'disabled_reason' => null])->save();
            $this->lock->event($user->id, 'two_step_on', null);
            $this->audit->audit('two_factor.enabled', $twoFactor, ['enabled' => false], ['enabled' => true]);
            SecurityNotices::sendAfterCommit($user, 'security.two_step_on');
        }, 2);
    }
}
