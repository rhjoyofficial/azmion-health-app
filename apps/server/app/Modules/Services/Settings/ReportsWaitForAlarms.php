<?php

declare(strict_types=1);

namespace App\Modules\Services\Settings;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * Labs send no report into a real record before a dangerous value in it reaches a doctor (plan-WP-22 decision 18). Nobody reads the
 * values of a picture until WP-18b; that package takes this check away.
 */
final class ReportsWaitForAlarms implements CrossSettingCheck
{
    private const string OPEN = 'services.lab_reports_open';

    private const string SAMPLE = 'system.sample_mode';

    public function keys(): array
    {
        return [self::OPEN, self::SAMPLE];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        $isOpen = $key === self::OPEN ? $value === true : $settings->bool(self::OPEN);
        $isSample = $key === self::SAMPLE ? $value === true : $settings->bool(self::SAMPLE);

        return $isOpen && ! $isSample ? 'labs cannot send reports outside sample mode until dangerous values in a report reach a doctor (WP-18b)' : null;
    }
}
