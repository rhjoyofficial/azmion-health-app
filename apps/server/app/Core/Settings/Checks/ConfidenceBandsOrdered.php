<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/** spec/08 2.12 `ai.confidence_bands`: whole basis points (the definition bounds them 0 to 10000), high above medium. */
final class ConfidenceBandsOrdered implements CrossSettingCheck
{
    public function keys(): array
    {
        return ['ai.confidence_bands'];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        if (! is_array($value)) {
            return null;
        }
        if (array_diff(array_keys($value), ['high', 'medium']) !== []) {
            return 'may hold only high and medium';
        }

        $high = $value['high'] ?? null;
        $medium = $value['medium'] ?? null;
        if (! is_int($high) || ! is_int($medium)) {
            return 'high and medium must be whole basis points';
        }

        return $high > $medium ? null : "high ({$high}) must be above medium ({$medium})";
    }
}
