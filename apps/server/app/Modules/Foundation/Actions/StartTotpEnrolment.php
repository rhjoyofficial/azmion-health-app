<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\TotpService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Starts an authenticator enrolment (plan-WP-07 decision 13; staff and doctors only, O1): a new secret goes into
 * `user_two_factor.pending_secret_enc` (encrypted); the method does not change until ConfirmTotp gets one right code.
 * A new start replaces an unconfirmed one. The route carries `step_up` (decision 25). Returns what the page shows
 * once: the QR (SVG data URI) and the secret text for typing by hand. Neither is ever logged.
 */
final class StartTotpEnrolment
{
    public function __construct(
        private readonly TotpService $totp,
        private readonly SecondStepLock $lock,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{secret: string, qr: string}
     *
     * @throws AuthorizationException for a patient or partner account
     */
    public function handle(User $user): array
    {
        if (! in_array($user->account_kind, ['staff', 'doctor'], true)) {
            throw new AuthorizationException('Authenticator apps are for staff and doctor accounts.');
        }

        $secret = $this->totp->newSecret();

        DB::transaction(function () use ($user, $secret): void {
            $this->lock->lockUser($user->id);
            $twoFactor = UserTwoFactor::query()->firstOrCreate(['user_id' => $user->id], ['method' => 'pin', 'enabled' => true]);
            $twoFactor->forceFill(['pending_secret_enc' => $secret])->save();
            $this->audit->audit('two_factor.totp_enrolment_started', $twoFactor, after: ['pending_secret_enc' => AuditLogger::CHANGED]);
        }, 2);

        return ['secret' => $secret, 'qr' => $this->totp->qrDataUri($user, $secret)];
    }
}
