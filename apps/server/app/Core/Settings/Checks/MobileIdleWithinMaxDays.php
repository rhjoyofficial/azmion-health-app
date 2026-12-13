<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/** spec/08 section 4 check 6: `sessions.mobile_idle_days.*` must not exceed `sessions.mobile_max_days.*`, per app. */
final class MobileIdleWithinMaxDays implements CrossSettingCheck
{
    private const string FIRST = 'sessions.mobile_idle_days';

    private const string SECOND = 'sessions.mobile_max_days';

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
        if (! is_array($first) || ! is_array($second)) {
            return null;
        }

        foreach ($first as $app => $idle) {
            $max = $second[$app] ?? null;
            if (is_int($idle) && is_int($max) && $idle > $max) {
                return "would let a {$app} app stay signed in idle ({$idle} days) longer than its longest sign-in ({$max} days)";
            }
        }

        return null;
    }
}
