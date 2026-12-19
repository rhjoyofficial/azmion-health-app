<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\PinHasher;
use App\Modules\Foundation\Support\PinPolicy;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\SecurityNotices;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The first PIN of an account that has none (plan-WP-07 decisions 10, 11, 23): the staff or doctor first sign-in
 * gate inside its admin-opened window (R7), after an admin reset of the second step. A PIN that exists is changed
 * only by ChangePin (old PIN) or ResetPin (phone code), never here. Typed twice; 6 digits, not easy to guess.
 * The PIN is also the PIN second step, so the account gets its `user_two_factor` row (method pin, on) when it has
 * none, and an open enrolment window is used up (single use, R7). Audited; the PIN never reaches a log.
 */
final class SetPin
{
    public function __construct(
        private readonly Clock $clock,
        private readonly PinHasher $hasher,
        private readonly SecondStepLock $lock,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws AuthProblem pin_mismatch, pin_format, pin_too_easy */
    public function handle(User $user, string $pin, string $pinAgain): void
    {
        self::assertAcceptable($pin, $pinAgain);

        // Run again once when PostgreSQL ends it (R17): the account is read inside, under the lock, so a second run writes
        // every column again instead of trusting a model the rolled-back first run changed (verifier round 5, R5-L1).
        DB::transaction(function () use ($user, $pin): void {
            $this->lock->lockUser($user->id);
            $account = User::query()->findOrFail($user->id);
            if ($account->pin_hash !== null) {
                throw new LogicException('SetPin: the account already has a PIN (use ChangePin or ResetPin)');
            }

            $now = $this->clock->now();
            $account->forceFill(['pin_hash' => $this->hasher->make($account->id, $pin), 'pin_changed_at' => $now])->save();
            $this->audit->audit('pin.set', $account, after: ['pin_hash' => AuditLogger::CHANGED, 'pin_changed_at' => $now]);

            $twoFactor = UserTwoFactor::query()->where('user_id', $user->id)->first();
            if ($twoFactor === null) {
                $twoFactor = UserTwoFactor::query()->create(['user_id' => $user->id, 'method' => 'pin', 'enabled' => true]);
                $this->audit->audit('two_factor.created', $twoFactor, after: ['method' => 'pin', 'enabled' => true]);
            } elseif ($twoFactor->enrol_until !== null) {
                $twoFactor->forceFill(['enrol_until' => null, 'enrol_opened_by' => null])->save();
                $this->audit->audit('two_factor.enrolled', $twoFactor, after: ['method' => $twoFactor->method]);
                // R7: every use of an admin-opened window is told to every active admin.
                SecurityNotices::sendToAdminsAfterCommit('security.enrol_window_used');
            }
        }, 2);
        $user->refresh();
    }

    /** The two typed PINs match and the PIN may be used (checked before anything is read or locked). */
    public static function assertAcceptable(string $pin, string $pinAgain): void
    {
        if (! hash_equals($pin, $pinAgain)) {
            throw AuthProblem::pinMismatch();
        }

        $problem = PinPolicy::problem($pin);
        if ($problem !== null) {
            throw $problem === PinPolicy::FORMAT ? AuthProblem::pinFormat() : AuthProblem::pinTooEasy();
        }
    }
}
