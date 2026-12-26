<?php

declare(strict_types=1);

namespace App\Modules\Vault\Settings;

use App\Core\Settings\Checks\SettingPair;
use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/** plan-WP-18 decision 48: no share window is offered that is longer than the longest one a person may choose. */
final class ShareCustomMaxCoversPresets implements CrossSettingCheck
{
    private const string FIRST = 'vault.share_window_presets';

    private const string SECOND = 'vault.share_custom_max_hours';

    public function keys(): array
    {
        return [self::FIRST, self::SECOND];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        $problem = SettingPair::problem(self::FIRST, self::SECOND, $key, $value, $effectiveFrom, $settings, $this->broken(...));

        // The words are put after the name of the setting that is saved. When that is the longest window, the choices offer too much.
        return $problem !== null && $key === self::SECOND && is_int($value)
            ? "cannot be {$value} hours: ".self::FIRST." {$problem}"
            : $problem;
    }

    private function broken(mixed $presets, mixed $longest): ?string
    {
        $hours = is_array($presets) ? array_filter($presets, is_int(...)) : [];
        if ($hours === [] || ! is_int($longest) || max($hours) <= $longest) {
            return null;
        }

        return 'would offer a share window ('.max($hours)." hours) longer than the longest one allowed ({$longest} hours)";
    }
}
