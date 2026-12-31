<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/** plan-WP-14 decision 8, `perks.doctor_signal`: exactly these four whole numbers, each inside its own limits. */
final class DoctorSignalNumbers implements CrossSettingCheck
{
    /** Key => [least, most]. More than 90 days would read too many consults for a page. */
    private const array LIMITS = ['share_bp' => [1, 10000], 'consults' => [1, 1000], 'all_bp' => [1, 10000], 'days' => [1, 90]];

    public function keys(): array
    {
        return ['perks.doctor_signal'];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        $names = implode(', ', array_keys(self::LIMITS));
        if (! is_array($value) || count($value) !== count(self::LIMITS) || array_diff_key(self::LIMITS, $value) !== []) {
            return "must have exactly the keys {$names}";
        }
        foreach (self::LIMITS as $name => [$least, $most]) {
            if (! is_int($value[$name]) || $value[$name] < $least || $value[$name] > $most) {
                return "{$name} must be a whole number from {$least} to {$most}";
            }
        }

        return null;
    }
}
