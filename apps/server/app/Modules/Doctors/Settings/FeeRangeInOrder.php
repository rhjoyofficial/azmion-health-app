<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Settings;

use App\Core\Settings\Checks\SettingPair;
use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/** plan-WP-11 decision 53: `payments.fee.min_taka` is never above `payments.fee.max_taka`; one single fee is allowed. */
final class FeeRangeInOrder implements CrossSettingCheck
{
    private const string FIRST = 'payments.fee.min_taka';

    private const string SECOND = 'payments.fee.max_taka';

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

        return "would leave the smallest fee ({$first} taka) above the largest fee ({$second} taka)";
    }
}
