<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Color\Contrast;
use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * spec/08 section 4 check 14, CR-12: `brand.colour_tokens` is refused when a text colour on its background fails WCAG
 * AA (4.5:1). Missing tokens take their design value first. The pairs are the ones the brand theme renders that need
 * no derived colour scale: text on surface, on_primary on primary, white on ai, danger and perk. The contrast maths is
 * the one shared class App\Core\Color\Contrast (WP-06); this check never computes it itself.
 */
final class BrandColoursPassContrast implements CrossSettingCheck
{
    private const string WHITE = '#FFFFFF';

    public function keys(): array
    {
        return [BrandColourTokenFormat::KEY];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        if (! is_array($value)) {
            return null; // BrandColourTokenFormat refuses it
        }

        $tokens = [...BrandColourTokenFormat::design(), ...$value];
        foreach ($tokens as $colour) {
            if (! is_string($colour) || ! Contrast::isHex($colour)) {
                return null; // BrandColourTokenFormat refuses it
            }
        }

        $pairs = [
            'text on surface' => [$tokens['text'] ?? null, $tokens['surface'] ?? null],
            'on_primary on primary' => [$tokens['on_primary'] ?? null, $tokens['primary'] ?? null],
            'white on ai' => [self::WHITE, $tokens['ai'] ?? null],
            'white on danger' => [self::WHITE, $tokens['danger'] ?? null],
            'white on perk' => [self::WHITE, $tokens['perk'] ?? null],
        ];
        $failing = [];
        foreach ($pairs as $name => [$foreground, $background]) {
            if (is_string($foreground) && is_string($background) && ! Contrast::passes($foreground, $background, Contrast::AA_TEXT)) {
                $failing[] = $name.' ('.number_format(Contrast::ratio($foreground, $background), 2).':1)';
            }
        }

        return $failing === [] ? null : 'fails WCAG AA contrast 4.5:1 for '.implode(', ', $failing);
    }
}
