<?php

declare(strict_types=1);

namespace App\Core\Color;

use InvalidArgumentException;

/**
 * WCAG 2.x contrast for #RRGGBB colours. The one owner of the contrast rule (plan-WP-06 R7):
 * the brand theme checks admin colours with it at render time, the settings save check
 * (spec/08 rule 14) and the settings editor import it. Pure: no settings, no state.
 */
final class Contrast
{
    /** AA minimum for body text (WCAG 1.4.3). */
    public const float AA_TEXT = 4.5;

    /** AA minimum for large text, icons, focus rings and field borders (WCAG 1.4.3, 1.4.11). */
    public const float AA_LARGE = 3.0;

    /** True only for a 7-character #RRGGBB value (no shorthand, no alpha, no trailing text). */
    public static function isHex(string $value): bool
    {
        return preg_match('/\A#[0-9A-Fa-f]{6}\z/', $value) === 1;
    }

    /** Relative luminance, 0 (black) to 1 (white). */
    public static function luminance(string $hex): float
    {
        if (! self::isHex($hex)) {
            throw new InvalidArgumentException('Contrast needs a #RRGGBB colour.');
        }

        $channels = array_map(
            static function (string $pair): float {
                $c = hexdec($pair) / 255;

                return $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
            },
            str_split(substr($hex, 1), 2),
        );

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }

    /** Contrast ratio of two colours, 1 to 21 (order does not matter). */
    public static function ratio(string $a, string $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    public static function passes(string $foreground, string $background, float $minimum = self::AA_TEXT): bool
    {
        return self::ratio($foreground, $background) >= $minimum;
    }

    /**
     * The pair when it passes, otherwise the fallback pair as a whole: replacing only one colour
     * could produce a third combination nobody checked.
     *
     * @return array{0: string, 1: string}
     */
    public static function pairOrFallback(
        string $foreground,
        string $background,
        string $fallbackForeground,
        string $fallbackBackground,
        float $minimum = self::AA_TEXT,
    ): array {
        return self::passes($foreground, $background, $minimum)
            ? [$foreground, $background]
            : [$fallbackForeground, $fallbackBackground];
    }
}
