<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/** plan-WP-13 decision 12, `payments.check_plan`: `minutes` is a list of 1 to 10 numbers, each larger than the one before; the two others are numbers. */
final class PaymentCheckPlan implements CrossSettingCheck
{
    public function keys(): array
    {
        return ['payments.check_plan'];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        if (! is_array($value)) {
            return null;
        }
        $minutes = $value['minutes'] ?? null;
        if (! is_array($minutes) || ! array_is_list($minutes) || $minutes === [] || count($minutes) > 10) {
            return 'minutes must be a list of 1 to 10 numbers';
        }
        $sorted = array_values(array_unique($minutes));
        sort($sorted);
        if ($sorted !== $minutes) {
            return 'minutes must rise from one number to the next';
        }

        return is_int($value['hourly_hours'] ?? null) && is_int($value['nightly_days'] ?? null) ? null : 'hourly_hours and nightly_days must be numbers';
    }
}
