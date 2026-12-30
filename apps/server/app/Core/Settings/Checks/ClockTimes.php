<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * spec/08 HH:MM values (Asia/Dhaka, 00:00 to 23:59): each item of `reminders.medicine_default_times`, and the
 * `from` / `to` pair of `notifications.quiet_hours` (exactly those two keys).
 */
final class ClockTimes implements CrossSettingCheck
{
    private const string LIST = 'reminders.medicine_default_times';

    private const string PAIR = 'notifications.quiet_hours';

    public function keys(): array
    {
        return [self::LIST, self::PAIR];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        if (! is_array($value)) {
            return null;
        }
        if ($key === self::PAIR && array_diff(array_keys($value), ['from', 'to']) !== []) {
            return 'may hold only from and to';
        }

        foreach ($value as $name => $time) {
            if (! is_string($time) || ! self::isClockTime($time)) {
                return ($key === self::PAIR ? "{$name} " : '').'must be a time as HH:MM (00:00 to 23:59)';
            }
        }

        // Morning, noon and night of a medicine: two bells at one time would be a dose twice (plan-WP-17 decision 37).
        return $key === self::LIST && count(array_unique($value)) !== count($value) ? 'must not hold the same time twice'
            : ($key === self::LIST && count($value) < 3 ? 'must hold at least three times: morning, noon and night' : null);
    }

    public static function isClockTime(string $time): bool
    {
        return preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d\z/', $time) === 1;
    }
}
