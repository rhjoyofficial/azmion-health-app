<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Settings;

use App\Core\Settings\Checks\SettingPair;
use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * plan-WP-11 decision 53: free times are made at least as far ahead as patients may book, so `slots.generate_ahead_days`
 * is never below `booking.max_days_ahead`. To let patients book further ahead, the first is raised before the second.
 */
final class SlotsCoverBookingDays implements CrossSettingCheck
{
    private const string FIRST = 'slots.generate_ahead_days';

    private const string SECOND = 'booking.max_days_ahead';

    public function keys(): array
    {
        return [self::FIRST, self::SECOND];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        return SettingPair::problem(self::FIRST, self::SECOND, $key, $value, $effectiveFrom, $settings, $this->broken(...));
    }

    private function broken(mixed $first, mixed $second): ?string
    {
        if (! is_int($first) || ! is_int($second) || $first >= $second) {
            return null;
        }

        return "would leave free times made {$first} days ahead while patients may book {$second} days ahead";
    }
}
