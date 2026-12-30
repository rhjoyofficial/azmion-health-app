<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * spec/08 HH:MM values (Asia/Dhaka, 00:00 to 23:59): each item of `reminders.medicine_default_times`, and the
 * `from` / `to` pairs of `notifications.quiet_hours` and `support.open_hours` (exactly those two keys).
 */
final class ClockTimes implements CrossSettingCheck
{
    private const string LIST = 'reminders.medicine_default_times';

    private const array PAIRS = ['notifications.quiet_hours', self::OPEN];

    private const string OPEN = 'support.open_hours';

    public function keys(): array
    {
        return [self::LIST, ...self::PAIRS];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        if (! is_array($value)) {
            return null;
        }
        if (in_array($key, self::PAIRS, true) && array_diff(array_keys($value), ['from', 'to']) !== []) {
            return 'may hold only from and to';
        }

        foreach ($value as $name => $time) {
            if (! is_string($time) || ! self::isClockTime($time)) {
                return ($key === self::LIST ? '' : "{$name} ").'must be a time as HH:MM (00:00 to 23:59)';
            }
        }

        // An open window over midnight would make "tomorrow at the opening" mean two days.
        if ($key === self::OPEN && ($value['from'] ?? '') >= ($value['to'] ?? '')) {
            return 'from must be before to';
        }

        // Morning, noon and night of a medicine (plan-WP-17 decision 37). That no time stands there twice is checked for every list.
        return $key === self::LIST && count($value) < 3 ? 'must hold at least three times: morning, noon and night' : null;
    }

    public static function isClockTime(string $time): bool
    {
        return preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d\z/', $time) === 1;
    }
}
