<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Notify\Pot;
use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * plan-WP-15 decisions 6 and 41: `sms.daily_parts` holds a whole number for every pot, `sms.per_person` its three counts in order.
 * Which keys they have is asked by their definition (required_keys).
 */
final class SmsAmounts implements CrossSettingCheck
{
    public const string PARTS = 'sms.daily_parts';

    public const string PER_PERSON = 'sms.per_person';

    public function keys(): array
    {
        return [self::PARTS, self::PER_PERSON];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        if (! is_array($value)) {
            return null;
        }
        $names = $key === self::PARTS
            ? array_map(fn (Pot $pot): string => $pot->value, Pot::cases())
            : ['normal_hour', 'normal_day', 'urgent_hour'];

        foreach ($names as $name) {
            if (! is_int($value[$name] ?? null)) {
                return "{$name} must be a whole number";
            }
        }
        if ($key === self::PER_PERSON && $value['normal_day'] < $value['normal_hour']) {
            return "normal_day ({$value['normal_day']}) must not be below normal_hour ({$value['normal_hour']})";
        }

        return null;
    }
}
