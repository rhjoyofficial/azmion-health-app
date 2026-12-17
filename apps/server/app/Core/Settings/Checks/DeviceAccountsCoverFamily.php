<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * spec/08 section 4 check 7, FR-FND-12: `fraud.max_accounts_per_device` must be at least `family.max_members` (a family
 * on one phone is not fraud).
 */
final class DeviceAccountsCoverFamily implements CrossSettingCheck
{
    private const string FIRST = 'fraud.max_accounts_per_device';

    private const string SECOND = 'family.max_members';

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

        return "would flag a full family on one phone as fraud ({$first} accounts per device, below the family size {$second})";
    }
}
