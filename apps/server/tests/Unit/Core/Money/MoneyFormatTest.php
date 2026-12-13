<?php

declare(strict_types=1);

use App\Core\Money\Money;
use App\Core\Money\MoneyFormat;
use App\Core\Time\DigitStyle;

it('shows the amount then the taka sign, no space, Latin digits by default', function (int $taka, string $expected): void {
    expect(MoneyFormat::short(Money::of($taka)))->toBe($expected);
})->with([
    'zero' => [0, '0৳'],
    'one digit' => [5, '5৳'],
    'three digits, no comma' => [999, '999৳'],
    'first comma' => [1_000, '1,000৳'],
    'the spec example' => [1_250, '1,250৳'],
    'tens of thousands' => [12_500, '12,500৳'],
    'lakhs, grouped in threes' => [1_250_000, '1,250,000৳'],
    'largest bigint, no float rounding' => [PHP_INT_MAX, '9,223,372,036,854,775,807৳'],
]);

it('shows Bangla digits when the setting says bangla, commas and sign unchanged', function (): void {
    expect(MoneyFormat::short(Money::of(1_250), DigitStyle::Bangla))->toBe('১,২৫০৳')
        ->and(MoneyFormat::short(Money::of(1_234_567_890), DigitStyle::Bangla))->toBe('১,২৩৪,৫৬৭,৮৯০৳')
        ->and(MoneyFormat::short(Money::zero(), DigitStyle::Bangla))->toBe('০৳');
});

it('writes "BDT 1,250" for prose and export headers', function (): void {
    expect(MoneyFormat::prose(Money::of(1_250)))->toBe('BDT 1,250')
        ->and(MoneyFormat::prose(Money::of(499), DigitStyle::Bangla))->toBe('BDT ৪৯৯')
        ->and(MoneyFormat::prose(Money::zero()))->toBe('BDT 0');
});

it('never shows decimals or a space before the sign', function (): void {
    $shown = MoneyFormat::short(Money::of(37));

    expect($shown)->not->toContain('.')
        ->and($shown)->not->toContain(' ')
        ->and($shown)->toEndWith('7৳');
});
