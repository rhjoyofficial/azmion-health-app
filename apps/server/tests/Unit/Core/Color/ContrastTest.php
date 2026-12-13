<?php

declare(strict_types=1);

use App\Core\Color\Contrast;

it('gives the WCAG 2.x ratio of two colours', function (): void {
    expect(Contrast::ratio('#FFFFFF', '#0E7C74'))->toEqualWithDelta(5.06, 0.01)
        ->and(Contrast::ratio('#000000', '#FFFFFF'))->toEqualWithDelta(21.0, 0.0001)
        ->and(Contrast::ratio('#0F1B2A', '#F7F9FA'))->toEqualWithDelta(16.43, 0.01)
        ->and(Contrast::ratio('#777777', '#777777'))->toEqualWithDelta(1.0, 0.0001);
});

it('is symmetric and case blind', function (): void {
    expect(Contrast::ratio('#0e7c74', '#ffffff'))->toBe(Contrast::ratio('#FFFFFF', '#0E7C74'));
});

it('gives relative luminance from 0 (black) to 1 (white)', function (): void {
    expect(Contrast::luminance('#000000'))->toBe(0.0)
        ->and(Contrast::luminance('#FFFFFF'))->toEqualWithDelta(1.0, 0.0001)
        ->and(Contrast::luminance('#808080'))->toEqualWithDelta(0.2159, 0.0001);
});

it('checks a pair against the AA minimums (4.5 text, 3 large text and graphics)', function (): void {
    expect(Contrast::AA_TEXT)->toBe(4.5)
        ->and(Contrast::AA_LARGE)->toBe(3.0)
        ->and(Contrast::passes('#FFFFFF', '#0E7C74'))->toBeTrue()
        ->and(Contrast::passes('#667085', '#EEF2F4'))->toBeFalse()
        ->and(Contrast::passes('#667085', '#EEF2F4', Contrast::AA_LARGE))->toBeTrue();
});

it('accepts only #RRGGBB hex', function (string $value, bool $valid): void {
    expect(Contrast::isHex($value))->toBe($valid);
})->with([
    ['#0E7C74', true],
    ['#0e7c74', true],
    ['0E7C74', false],
    ['#FFF', false],
    ['#0E7C7480', false],
    ['#GGGGGG', false],
    ["#0E7C74\n", false],
    ['#fff;}</style><script>alert(1)</script>', false],
    ['', false],
]);

it('refuses anything that is not #RRGGBB instead of guessing', function (): void {
    Contrast::ratio('#FFF', '#000000');
})->throws(InvalidArgumentException::class);

it('keeps a passing pair and replaces a failing pair as a whole with the fallback pair', function (): void {
    expect(Contrast::pairOrFallback('#FFFFFF', '#0E7C74', '#FFFFFF', '#0A5F59'))->toBe(['#FFFFFF', '#0E7C74'])
        ->and(Contrast::pairOrFallback('#FFFFFF', '#7FD0C6', '#FFFFFF', '#0E7C74'))->toBe(['#FFFFFF', '#0E7C74'])
        ->and(Contrast::pairOrFallback('#667085', '#EEF2F4', '#344054', '#EEF2F4', Contrast::AA_LARGE))->toBe(['#667085', '#EEF2F4'])
        ->and(Contrast::pairOrFallback('#98A2B3', '#FFFFFF', '#344054', '#FFFFFF', Contrast::AA_LARGE))->toBe(['#344054', '#FFFFFF']);
});
