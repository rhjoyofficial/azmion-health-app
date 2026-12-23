<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Settings;

use App\Core\Settings\Checks\SettingPair;
use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * plan-WP-08 decision 51: LastNotice reads in the security log whether a number changed or a login was locked while an
 * accepted deletion waited, so `data_rights.deletion_wait_days` is at most `retention.auth_events.days`. Without this a short
 * log would let a deletion run on a notice that reached the wrong hands. Registered by the Accounts module provider.
 */
final class DeletionWaitWithinSecurityLog implements CrossSettingCheck
{
    private const string FIRST = 'data_rights.deletion_wait_days';

    private const string SECOND = 'retention.auth_events.days';

    public function keys(): array
    {
        return [self::FIRST, self::SECOND];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        return SettingPair::problem(self::FIRST, self::SECOND, $key, $value, $effectiveFrom, $settings, $this->broken(...));
    }

    private function broken(mixed $wait, mixed $kept): ?string
    {
        if (! is_int($wait) || ! is_int($kept) || $wait <= $kept) {
            return null;
        }

        return "would delete the security log ({$kept} days) before an accepted deletion ends ({$wait} days)";
    }
}
