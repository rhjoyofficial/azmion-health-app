<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * The cool-off after a PIN reset (spec/03 6.3, `security.pin_reset_cooloff_hours`, 24 by default): a SIM-swap
 * attacker who reset the PIN by phone code must not export records or open recordings at once. WP-07 only answers
 * the question; WP-16 (recordings) and WP-25 (exports) refuse their actions while it is true.
 */
final class PinResetCooloff
{
    public function __construct(
        private readonly Clock $clock,
        private readonly SettingsService $settings,
    ) {}

    /** When the cool-off of the user's last PIN reset ends, or null when there was no reset. */
    public function endsAt(User $user): ?CarbonImmutable
    {
        $resetAt = $user->pin_reset_at;

        return $resetAt === null
            ? null
            : CarbonImmutable::instance($resetAt)->utc()->addHours($this->settings->int('security.pin_reset_cooloff_hours'));
    }

    /** True while sensitive actions must wait after a PIN reset. */
    public function active(User $user): bool
    {
        $endsAt = $this->endsAt($user);

        return $endsAt !== null && $endsAt->greaterThan($this->clock->now());
    }
}
