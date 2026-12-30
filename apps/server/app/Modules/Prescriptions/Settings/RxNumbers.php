<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Settings;

use App\Core\Settings\Checks\SettingPair;
use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\Prescriptions\Enums\DoseUnit;
use Carbon\CarbonImmutable;

/**
 * plan-WP-17 decision 41: the ages of the pregnancy question in order, the doctor reminded before the office hears of it, and a whole
 * number for every unit of `rx.ask_above_units`.
 */
final class RxNumbers implements CrossSettingCheck
{
    private const string UNITS = 'rx.ask_above_units';

    /** The first is not above the second. */
    private const array PAIRS = [
        ['rx.pregnancy_from_age', 'rx.pregnancy_to_age'],
        ['rx.unsigned_remind_minutes', 'rx.unsigned_office_minutes'],
    ];

    public function keys(): array
    {
        return [self::UNITS, ...self::PAIRS[0], ...self::PAIRS[1]];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        if ($key === self::UNITS) {
            return is_array($value) ? self::units($value) : null;
        }
        foreach (self::PAIRS as [$first, $second]) {
            if (in_array($key, [$first, $second], true)) {
                return SettingPair::problem($first, $second, $key, $value, $effectiveFrom, $settings, static fn (mixed $low, mixed $high): ?string => $low > $high ? "{$first} ({$low}) must not be above {$second} ({$high})" : null);
            }
        }

        return null;
    }

    /** @param  array<array-key, mixed>  $value */
    private static function units(array $value): ?string
    {
        $known = array_column(DoseUnit::cases(), 'value');
        foreach ($value as $unit => $most) {
            if (! in_array($unit, $known, true)) {
                return "holds the unknown unit {$unit}";
            }
            if (! is_int($most) || $most < 1) {
                return "{$unit} must be a whole number, 1 or more";
            }
        }

        return null;
    }
}
