<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Support\Facades\DB;

/**
 * Step-up is fresh (plan-WP-07 decision 25) while the signed-in person's CURRENT device session (not revoked, not
 * ended) had a PIN or authenticator code confirmed less than `sessions.step_up_minutes` ago (`device_sessions.
 * step_up_at`, written by the StepUp Action). One indexed read by primary key; no cache, so a revoke counts at once.
 * Anything unknown (no user, no device session, another user's row) says no.
 */
final class StepUpGateImpl implements StepUpGate
{
    public function __construct(
        private readonly AuthFactory $auth,
        private readonly CurrentDeviceSession $device,
        private readonly Clock $clock,
        private readonly SettingsService $settings,
    ) {}

    public function isFresh(): bool
    {
        $user = $this->auth->guard()->user();
        if (! $user instanceof User) {
            return false;
        }
        $deviceSessionId = $this->device->id($user);
        if ($deviceSessionId === null) {
            return false;
        }

        $minutes = $this->settings->int('sessions.step_up_minutes');
        $since = $this->clock->now()->subMinutes($minutes)->format('Y-m-d H:i:s.uP');

        return DB::table('device_sessions')
            ->where('id', $deviceSessionId)
            ->where('user_id', $user->id)
            ->whereNull('revoked_at')
            ->whereNull('ended_at')
            ->where('step_up_at', '>', $since)
            ->exists();
    }
}
