<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * spec/08 section 4 check 3: `access.consult_window_days` must be at least `followup.report_window_days` (the doctor
 * needs the record during the free follow-up). The follow-up window may be set per speciality and per doctor, so a
 * global access window is tested against every override (R11).
 */
final class ConsultWindowCoversFollowUp implements CrossSettingCheck
{
    private const string FIRST = 'access.consult_window_days';

    private const string SECOND = 'followup.report_window_days';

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

        return "would leave the record access window ({$first} days) shorter than the free follow-up window ({$second} days)";
    }
}
