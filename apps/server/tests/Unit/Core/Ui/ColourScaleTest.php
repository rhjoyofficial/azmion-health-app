<?php

declare(strict_types=1);

use App\Core\Color\Contrast;
use App\Core\Ui\BrandTokens;
use App\Core\Ui\ColourScale;

it('mixes in linear sRGB: zero keeps the colour, one gives the other colour', function (): void {
    expect(ColourScale::mix('#0E7C74', '#FFFFFF', 0.0))->toBe('#0E7C74')
        ->and(ColourScale::mix('#0E7C74', '#FFFFFF', 1.0))->toBe('#FFFFFF')
        ->and(ColourScale::mix('#0E7C74', '#000000', 1.0))->toBe('#000000');
});

it('returns the exact Figma scale when the token is the design value', function (): void {
    expect(ColourScale::forToken('primary', '#0e7c74'))->toBe(BrandTokens::DESIGN_SCALES['primary'])
        ->and(ColourScale::forToken('ai', '#5B47D6'))->toBe(BrandTokens::DESIGN_SCALES['ai'])
        ->and(ColourScale::forToken('perk', '#8A5F00'))->toBe(BrandTokens::DESIGN_SCALES['perk'])
        ->and(ColourScale::forToken('danger', '#C62828'))->toBe(BrandTokens::DESIGN_SCALES['danger']);
});

it('derives every step of an admin colour, the base kept at its own step', function (): void {
    $scale = ColourScale::forToken('primary', '#6B3FA0');

    expect(array_keys($scale))->toBe(array_keys(BrandTokens::DESIGN_SCALES['primary']))
        ->and($scale[600])->toBe('#6B3FA0');

    foreach ($scale as $hex) {
        expect(Contrast::isHex($hex))->toBeTrue();
    }
});

it('derives a scale that only gets darker from 50 to 900', function (string $token, string $base): void {
    $luminances = array_map(Contrast::luminance(...), array_values(ColourScale::forToken($token, $base)));

    for ($i = 1; $i < count($luminances); $i++) {
        expect($luminances[$i])->toBeLessThan($luminances[$i - 1]);
    }
})->with([
    ['primary', '#6B3FA0'],
    ['primary', '#2E86DE'],
    ['ai', '#0B6E4F'],
    ['perk', '#7A4E00'],
    ['danger', '#B00020'],
]);

it('refuses a token name without a scale and a value that is not #RRGGBB', function (): void {
    expect(fn () => ColourScale::forToken('text', '#000000'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ColourScale::forToken('primary', 'teal'))->toThrow(InvalidArgumentException::class);
});
