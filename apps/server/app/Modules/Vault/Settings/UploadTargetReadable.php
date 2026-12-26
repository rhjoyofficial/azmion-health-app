<?php

declare(strict_types=1);

namespace App\Modules\Vault\Settings;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\Vault\Support\UploadLimits;
use Carbon\CarbonImmutable;

/** plan-WP-18 decision 10 (h): a report is never made so small that nobody can read it. */
final class UploadTargetReadable implements CrossSettingCheck
{
    public function keys(): array
    {
        return ['uploads.target_kb'];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        return is_int($value) && $value < UploadLimits::MIN_TARGET_KB
            ? 'would make small print unreadable (at least '.UploadLimits::MIN_TARGET_KB.' KB)'
            : null;
    }
}
