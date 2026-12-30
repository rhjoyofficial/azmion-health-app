<?php

declare(strict_types=1);

namespace App\Modules\Vault\Settings;

use App\Core\Settings\Checks\SettingPair;
use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/** plan-WP-18 decision 48: a value never joins an alert that should have been taken by then. */
final class FoldWithinAcknowledge implements CrossSettingCheck
{
    private const string FIRST = 'alerts.critical_fold_minutes';

    private const string SECOND = 'alerts.critical_ack_minutes';

    public function keys(): array
    {
        return [self::FIRST, self::SECOND];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        return SettingPair::problem(self::FIRST, self::SECOND, $key, $value, $effectiveFrom, $settings, $this->broken(...));
    }

    private function broken(mixed $fold, mixed $acknowledge): ?string
    {
        return ! is_int($fold) || ! is_int($acknowledge) || $fold <= $acknowledge ? null
            : "would let a value join an alert for {$fold} minutes, longer than the {$acknowledge} minutes a doctor has to take it";
    }
}
