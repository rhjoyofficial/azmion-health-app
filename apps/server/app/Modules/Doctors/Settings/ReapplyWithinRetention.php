<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Settings;

use App\Core\Settings\Checks\SettingPair;
use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * plan-WP-11 R7 (5): the wait after a rejection is never longer than the time a rejected application is kept. The
 * application is erased at that time, and the wait would be forgotten with it.
 */
final class ReapplyWithinRetention implements CrossSettingCheck
{
    private const string FIRST = 'doctors.reapply_after_days';

    private const string SECOND = 'retention.doctor_applications.rejected_days';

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
        if (! is_int($first) || ! is_int($second) || $first <= $second) {
            return null;
        }

        return "would make a rejected doctor wait {$first} days while the application is erased after {$second} days";
    }
}
