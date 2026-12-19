<?php

declare(strict_types=1);

namespace App\Core\Settings\Warnings;

use App\Core\Settings\ConfirmWarning;
use App\Core\Settings\Models\SettingDefinition;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Settings\WarningText;

/**
 * plan-WP-09 decisions 8 and 52 (b): one of the 13 sign-in limits set stricter than its catalogue default may lock
 * people out of sign-in. Stricter means: fewer tries, a shorter code life, fewer PIN resets, a longer lock, fewer
 * session days, or a smaller rate (fewer requests per minute) on any one limiter key.
 */
final class SignInLimitStricterWarning implements ConfirmWarning
{
    /** A smaller number is stricter. */
    private const array FEWER = ['otp.valid_minutes', 'otp.max_attempts', 'pin.max_attempts', 'pin.daily_lock_attempts', 'pin.resets_per_7_days'];

    /** A larger number is stricter. */
    private const array LONGER = ['pin.lock_minutes'];

    /** Days per account kind: a smaller number on any kind is stricter. */
    private const array DAY_MAPS = ['sessions.mobile_max_days', 'sessions.mobile_idle_days'];

    /** Limiters as {name: [count, minutes]}: a smaller rate on any name is stricter. */
    private const array RATES = ['rate_limits.otp_send', 'rate_limits.otp_verify', 'rate_limits.pin_verify', 'rate_limits.second_step', 'rate_limits.two_factor'];

    public function keys(): array
    {
        return [...self::FEWER, ...self::LONGER, ...self::DAY_MAPS, ...self::RATES];
    }

    public function warnings(string $key, mixed $value, SettingScope $scope, SettingsService $settings): array
    {
        $default = SettingDefinition::query()->find($key)?->default_value;

        return $this->stricter($key, $value, $default)
            ? [new WarningText('admin_settings.warning.sign_in_stricter')]
            : [];
    }

    private function stricter(string $key, mixed $value, mixed $default): bool
    {
        if (in_array($key, self::FEWER, true)) {
            return is_int($value) && is_int($default) && $value < $default;
        }
        if (in_array($key, self::LONGER, true)) {
            return is_int($value) && is_int($default) && $value > $default;
        }
        if (! is_array($value) || ! is_array($default)) {
            return false;
        }
        foreach ($default as $name => $was) {
            $now = $value[$name] ?? null;
            if (in_array($key, self::DAY_MAPS, true) ? (is_int($now) && is_int($was) && $now < $was) : self::slowerRate($now, $was)) {
                return true;
            }
        }

        return false;
    }

    /** [count, minutes] against the default pair: count / minutes below the default's, compared without division. */
    private static function slowerRate(mixed $now, mixed $was): bool
    {
        if (! is_array($now) || ! is_array($was) || count($now) !== 2 || count($was) !== 2) {
            return false;
        }
        [$count, $minutes] = array_values($now);
        [$wasCount, $wasMinutes] = array_values($was);
        if (! is_int($count) || ! is_int($minutes) || ! is_int($wasCount) || ! is_int($wasMinutes) || $minutes < 1 || $wasMinutes < 1) {
            return false;
        }

        return $count * $wasMinutes < $wasCount * $minutes;
    }
}
