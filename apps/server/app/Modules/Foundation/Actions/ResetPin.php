<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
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
 * forced reset, starts the cool-off (`pin_reset_at`, PinResetCooloff), signs out every other device (R2: their
 * tokens die at once), writes `pin_reset`, the audit row and the notice.
 */
final class ResetPin
{
    public function __construct(
        private readonly Clock $clock,
        private readonly SettingsService $settings,
        private readonly PinHasher $hasher,
        private readonly SecondStepLock $lock,
        private readonly DeviceSessionRevoker $revoker,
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

        $problem = $this->lock->run(function () use ($user, $pin, $keepDeviceSessionId): ?AuthProblem {
            $this->lock->lockUser($user->id);
            $now = $this->clock->now();

            $resets = (int) DB::scalar("SELECT count(*) FROM auth_events WHERE user_id = ? AND event = 'pin_reset' AND occurred_at > ?",
                [$user->id, $this->lock->time($now->subDays(7))]);
            if ($resets >= $this->settings->int('pin.resets_per_7_days')) {
                $this->lock->refuse(AuthProblem::pinResetsExhausted());
            }

            $user->forceFill([
                'pin_hash' => $this->hasher->make($user->id, $pin),
                'pin_changed_at' => $now,
                'pin_reset_at' => $now,
                'pin_reset_required' => false,
                'pin_locked_until' => null,
            ])->save();
            $this->lock->event($user->id, 'pin_reset', SecondStepLock::PIN, $now);
            $revoked = $this->revoker->revokeAll($user->id, $keepDeviceSessionId);
            $this->audit->audit('pin.reset', $user,
                after: ['pin_hash' => AuditLogger::CHANGED, 'pin_reset_at' => $now, 'devices_signed_out_count' => count($revoked)]);
            SecurityNotices::sendAfterCommit($user, 'security.pin_reset');

            return null;
        });

        if ($problem instanceof AuthProblem) {
            throw $problem;
        }
    }
}
