<?php

declare(strict_types=1);

namespace App\Modules\Services\Settings;

use App\Core\Settings\Checks\ClockTimes;
use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/** `services.windows`: parts of one day as HH:MM-HH:MM, in order and without two at one time (plan-WP-22, settings). */
final class VisitWindows implements CrossSettingCheck
{
    private const string KEY = 'services.windows';

    public function keys(): array
    {
        return [self::KEY];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        $end = '';
        foreach (is_array($value) ? $value : [] as $window) {
            $parts = is_string($window) ? explode('-', $window) : [];
            if (count($parts) !== 2 || ! ClockTimes::isClockTime($parts[0]) || ! ClockTimes::isClockTime($parts[1]) || $parts[0] >= $parts[1]) {
                return 'must be parts of one day as HH:MM-HH:MM';
            }
            if ($parts[0] < $end) {
                return 'must be in the order of the day, and no two at one time';
            }
            $end = $parts[1];
        }

        return null;
    }
}
