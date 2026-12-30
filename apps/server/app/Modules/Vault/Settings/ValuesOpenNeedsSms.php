<?php

declare(strict_types=1);

namespace App\Modules\Vault\Settings;

use App\Core\Notify\Sms\SmsSender;
use App\Core\Settings\Checks\SettingPair;
use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * plan-WP-18 decision 48: real people do not type dangerous values while nobody could be told by SMS that no doctor answered. Asked when one
 * of the two is saved; a service that goes away later is a matter for monitoring.
 */
final readonly class ValuesOpenNeedsSms implements CrossSettingCheck
{
    private const string FIRST = 'vault.values_open';

    private const string SECOND = 'system.sample_mode';

    public function __construct(private SmsSender $sms) {}

    public function keys(): array
    {
        return [self::FIRST, self::SECOND];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        if ($this->sms->available()) {
            return null;
        }

        return SettingPair::problem(self::FIRST, self::SECOND, $key, $value, $effectiveFrom, $settings, static fn (mixed $isOpen, mixed $isSample): ?string => $isOpen === true && $isSample === false
            ? 'would open the typing of values to real people while no SMS can be sent: nobody would hear that no doctor answered' : null);
    }
}
