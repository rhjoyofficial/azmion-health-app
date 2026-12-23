<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Settings;

use App\Core\Settings\Checks\SettingPair;
use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * plan-WP-08 decision 47: the download link of a data export must not outlive its file, so
 * `data_rights.export_link_hours` is at most `retention.exports.days` x 24. Registered by the Accounts module provider.
 */
final class ExportLinkWithinRetention implements CrossSettingCheck
{
    private const string FIRST = 'data_rights.export_link_hours';

    private const string SECOND = 'retention.exports.days';

    public function keys(): array
    {
        return [self::FIRST, self::SECOND];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        return SettingPair::problem(self::FIRST, self::SECOND, $key, $value, $effectiveFrom, $settings, $this->broken(...));
    }

    private function broken(mixed $hours, mixed $days): ?string
    {
        if (! is_int($hours) || ! is_int($days) || $hours <= $days * 24) {
            return null;
        }

        return "would let an export link ({$hours} hours) outlive its file ({$days} days = ".($days * 24).' hours)';
    }
}
