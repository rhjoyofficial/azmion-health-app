<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * The years of a health record count from the last look of the patient or a doctor too (HealthRecordYears). Was the access log emptied
 * sooner, then that look would be forgotten and the record would go too early (plan-WP-25 decision 7).
 */
final class LooksKeptAsLongAsTheRecord implements CrossSettingCheck
{
    private const string FIRST = 'retention.health_records.years_after_last_activity';

    private const string SECOND = 'retention.access_logs.years';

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

        return "would forget who looked into a health record after {$second} years, while the record is kept {$first} years after the last look";
    }
}
