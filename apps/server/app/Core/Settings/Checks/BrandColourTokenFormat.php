<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\Models\SettingDefinition;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * spec/08 2.1 `brand.colour_tokens` format: an object of the fixed design token names (the names of the catalogue
 * default, the design system values), each a #RRGGBB colour. A missing token falls back to its design value, so a
 * partial object is fine. Contrast is check 14 (BrandColoursPassContrast).
 */
final class BrandColourTokenFormat implements CrossSettingCheck
{
    public const string KEY = 'brand.colour_tokens';

    public function keys(): array
    {
        return [self::KEY];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            return 'must be an object of colour tokens';
        }

        $names = array_keys(self::design());
        sort($names);
        foreach ($value as $name => $colour) {
            if (! in_array($name, $names, true)) {
                return "has the unknown token {$name}; tokens: ".implode(', ', $names);
            }
            if (! is_string($colour) || preg_match('/\A#[0-9A-Fa-f]{6}\z/', $colour) !== 1) {
                return "{$name} must be a #RRGGBB colour";
            }
        }

        return null;
    }

    /**
     * The design system values: the catalogue default (plan-WP-05 decision 17), used for every missing token.
     *
     * @return array<string, string>
     */
    public static function design(): array
    {
        $default = SettingDefinition::query()->find(self::KEY)?->default_value;

        return is_array($default) ? array_filter($default, is_string(...)) : [];
    }
}
