<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\SentInvitations;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\DeviceSessionRevoker;
use App\Modules\Foundation\Support\PinHasher;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\SecurityNotices;
use Illuminate\Support\Facades\DB;

/**
 * A new PIN after a fresh phone code (FL-02, spec/03 6.3; plan-WP-07 R1): patient-side accounts only. Staff, doctor
 * and partner accounts never reset a second step by SMS; they use a recovery code or ask an admin (ResetSecondStep),
 * so here they get 423 `ask_admin`. The caller (the forgot-PIN flow) has already consumed a `pin_reset` ticket.
 *
 * At most `pin.resets_per_7_days` resets in 7 days (429 `pin_resets_exhausted`). The reset clears the lock and the
 * forced reset, starts the cool-off (`pin_reset_at`, PinResetCooloff), ends the invitations the account has sent (WP-08
 * review RW8AF2: a lost phone may have sent them), signs out every other device (R2: their tokens die at once), writes
 * `pin_reset`, the audit row and the notice. ChangePin, by someone who knows the old PIN, ends no invitation.
 */
final class ResetPin
{
    public function __construct(
        private readonly Clock $clock,
        private readonly SettingsService $settings,
        private readonly PinHasher $hasher,
        private readonly SecondStepLock $lock,
        private readonly DeviceSessionRevoker $revoker,
        private readonly SentInvitations $invitations,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  string|null  $keepDeviceSessionId  the device the reset is done on, if it already has a session
     *
     * @throws AuthProblem ask_admin, pin_mismatch, pin_format, pin_too_easy, pin_resets_exhausted
     */
    public function handle(User $user, string $pin, string $pinAgain, ?string $keepDeviceSessionId = null): void
    {
        if ($user->account_kind !== 'patient') {
            throw AuthProblem::askAdmin();
        }
        SetPin::assertAcceptable($pin, $pinAgain);

        // run() runs the block again once when PostgreSQL ends it (R17). The account is read inside, under the lock, so a
        // second run starts from what is stored: the model the caller passed, saved in a first run that was rolled back,
        // would believe its values are stored and leave the lock and the forced reset in place (verifier round 5, R5-L1).
        $problem = $this->lock->run(function () use ($user, $pin, $keepDeviceSessionId): ?AuthProblem {
            $this->lock->lockUser($user->id);
            $account = User::query()->findOrFail($user->id);
            $now = $this->clock->now();

            // Counted from the day the owner got the number back, when there is one: the resets before it were the thief's
            // (plan-WP-08 decision 37, the way back).
            $resets = (int) DB::scalar("SELECT count(*) FROM auth_events WHERE user_id = ? AND event = 'pin_reset' AND occurred_at > ?
                AND occurred_at > coalesce((SELECT max(occurred_at) FROM auth_events WHERE user_id = ? AND event = 'number_returned'), '-infinity')",
                [$account->id, $this->lock->time($now->subDays(7)), $account->id]);
            if ($resets >= $this->settings->int('pin.resets_per_7_days')) {
                $this->lock->refuse(AuthProblem::pinResetsExhausted());
            }

            $account->forceFill([
                'pin_hash' => $this->hasher->make($account->id, $pin),
                'pin_changed_at' => $now,
                'pin_reset_at' => $now,
                'pin_reset_required' => false,
                'pin_locked_until' => null,
            ])->save();
            $this->lock->event($account->id, 'pin_reset', SecondStepLock::PIN, $now);
            // Before the device rows, the order of LockAccount.
            $this->invitations->endAll($account->id, SentInvitations::PIN_RESET);
            $revoked = $this->revoker->revokeAll($account->id, $keepDeviceSessionId);
            $this->audit->audit('pin.reset', $account,
                after: ['pin_hash' => AuditLogger::CHANGED, 'pin_reset_at' => $now, 'devices_signed_out_count' => count($revoked)]);
            SecurityNotices::sendAfterCommit($account, 'security.pin_reset');

            return null;
        });

        if ($problem instanceof AuthProblem) {
            throw $problem;
        }
        $user->refresh();
    }
}
