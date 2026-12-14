<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Database\Casts\Bytea;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\SignIn\DeviceInfo;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\SecurityNotices;
use Illuminate\Support\Facades\DB;

/**
 * The device session of a finished sign-in (plan-WP-07 decisions 21 and 22, R4): one row per browser or install. A
 * presented trust token of THIS user on a non-revoked, trusted row of the same app reuses that row (a new web session
 * or token on it, `ended_at` cleared); anything else is a new device: a new row, the `new_device` event and the
 * notice "New sign-in on {device}" to the person's other devices (T01, T03). `second_step_at` is set when a second
 * step was passed on this sign-in (the prescription signing guard of WP-17 reads it). Runs in the caller's
 * transaction (the sign-in, or RegisterPatient's single transaction).
 */
final class StartDeviceSession
{
    public function __construct(
        private readonly Clock $clock,
        private readonly SecondStepLock $lock,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array{0: DeviceSession, 1: bool} the device session and whether it is a new device */
    public function handle(User $user, DeviceInfo $device, bool $secondStepPassed): array
    {
        return DB::transaction(function () use ($user, $device, $secondStepPassed): array {
            $now = $this->clock->now();
            $known = $this->knownRow($user, $device);

            if ($known instanceof DeviceSession) {
                $known->forceFill([
                    'ended_at' => null,
                    'last_seen_at' => $now,
                    'ip_last' => $device->ip,
                    'second_step_at' => $secondStepPassed ? $now : $known->getAttribute('second_step_at'),
                    'step_up_at' => null,
                    'updated_at' => $now,
                ])->save();
                $this->audit->audit('device_session.resumed', $known, after: ['app' => $known->getAttribute('app')]);

                return [$known, false];
            }

            $session = DeviceSession::query()->create([
                'user_id' => $user->id,
                'app' => $device->app,
                'platform' => $device->platform,
                'device_fingerprint_hash' => $device->fingerprintHash,
                'device_name' => $device->name,
                'last_seen_at' => $now,
                'ip_last' => $device->ip,
                'second_step_at' => $secondStepPassed ? $now : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->lock->event($user->id, 'new_device', null, $now, (string) $session->getKey());
            $this->audit->audit('device_session.started', $session, after: ['app' => $device->app, 'platform' => $device->platform]);
            $others = DB::table('device_sessions')->where('user_id', $user->id)->where('id', '<>', $session->getKey())
                ->whereNull('revoked_at')->exists();
            if ($others) {
                SecurityNotices::sendAfterCommit($user, 'security.new_sign_in', ['device' => $device->name]);
            }

            return [$session, true];
        });
    }

    /** The row the presented trust token proves for this user and app, or null (decision 21: proven, never claimed). */
    public function knownRow(User $user, DeviceInfo $device): ?DeviceSession
    {
        $hash = $device->trustTokenHash($user->account_kind);
        if ($hash === null) {
            return null;
        }

        return DeviceSession::query()
            ->where('trust_token_hash', Bytea::literal($hash))
            ->where('user_id', $user->id)
            ->where('app', $device->app)
            ->whereNull('revoked_at')
            ->whereNotNull('trusted_at')
            ->first();
    }
}
