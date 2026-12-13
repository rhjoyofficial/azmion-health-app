<?php

declare(strict_types=1);

namespace App\Core\Ui;

use App\Core\Color\Contrast;
use InvalidArgumentException;

/**
 * Derives the shade scale of a brand colour on the server (plan-WP-06 decision 11), so the result
 * can be contrast-checked before it reaches a screen and is the same on the web, in PDFs and in the
 * app config. When the token equals the design value, the exact Figma scale is returned (default
 * screens match Figma pixel for pixel). Otherwise each step mixes the base with white (lighter
 * steps) or black (darker steps) in linear sRGB at the fixed amounts below; the base keeps its step.
 */
final class ColourScale
{
    /** Share of white mixed in for a step lighter than the base. */
    private const array WHITE = [50 => 0.92, 100 => 0.82, 200 => 0.68, 300 => 0.5, 400 => 0.28, 500 => 0.12, 600 => 0.05];

    /** Share of black mixed in for a step darker than the base. */
    private const array BLACK = [700 => 0.2, 800 => 0.36, 900 => 0.52];

    /**
     * The scale the kit uses for a token (primary, ai, perk, danger), step => #RRGGBB, lightest first.
     *
     * @return array<int, string>
     */
    public static function forToken(string $token, string $value): array
    {
        $design = BrandTokens::DESIGN_SCALES[$token] ?? throw new InvalidArgumentException("No colour scale for the token {$token}.");
        if (! Contrast::isHex($value)) {
            throw new InvalidArgumentException('A colour scale needs a #RRGGBB base.');
        }

        $base = strtoupper($value);
        $baseStep = BrandTokens::BASE_STEPS[$token];

        if ($base === ($design[$baseStep] ?? null)) {
            return $design;
        }

        $scale = [];
        foreach (array_keys($design) as $step) {
            $scale[$step] = match (true) {
                $step === $baseStep => $base,
                $step < $baseStep => self::mix($base, '#FFFFFF', self::WHITE[$step]),
                default => self::mix($base, '#000000', self::BLACK[$step] ?? 0.0),
            };
        }

        return $scale;
    }

    /** $amount (0 to 1) of $with mixed into $hex, in linear light. */
    public static function mix(string $hex, string $with, float $amount): string
    {
        $from = self::linear($hex);
        $to = self::linear($with);
        $out = '#';

        foreach ([0, 1, 2] as $i) {
            $linear = $from[$i] + ($to[$i] - $from[$i]) * $amount;
            $srgb = $linear <= 0.0031308 ? $linear * 12.92 : 1.055 * ($linear ** (1 / 2.4)) - 0.055;
            $out .= sprintf('%02X', (int) round(max(0.0, min(1.0, $srgb)) * 255));
        }

        return $out;
    }

    /** @return array{0: float, 1: float, 2: float} */
    private static function linear(string $hex): array
    {
        $channels = array_map(
            static function (string $pair): float {
                $c = hexdec($pair) / 255;

                return $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
            },
            str_split(substr($hex, 1), 2),
        );

        return [$channels[0], $channels[1], $channels[2]];
    }
}
