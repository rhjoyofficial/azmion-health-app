<?php

declare(strict_types=1);

use App\Core\Money\Money;
use App\Core\Money\MoneyFormat;
use App\Core\Money\NumberGrouping;
use App\Core\Time\DigitStyle;

it('shows the amount then the taka sign, no space, Latin digits and lakh grouping by default', function (int $taka, string $expected): void {
    expect(MoneyFormat::short(Money::of($taka)))->toBe($expected);
})->with([
    'zero' => [0, '0৳'],
    'one digit' => [5, '5৳'],
    'three digits, no comma' => [999, '999৳'],
    'first comma' => [1_000, '1,000৳'],
    'the spec example' => [1_250, '1,250৳'],
    'tens of thousands' => [12_500, '12,500৳'],
    'one lakh' => [100_000, '1,00,000৳'],
    'lakhs, last three then pairs' => [1_250_000, '12,50,000৳'],
    'one crore' => [10_000_000, '1,00,00,000৳'],
    'largest bigint, no float rounding' => [PHP_INT_MAX, '92,23,37,20,36,85,47,75,807৳'],
]);

it('groups in threes when the setting says international', function (int $taka, string $expected): void {
    expect(MoneyFormat::short(Money::of($taka), DigitStyle::Latin, NumberGrouping::International))->toBe($expected);
})->with([
    'three digits' => [999, '999৳'],
    'first comma' => [1_000, '1,000৳'],
    'millions' => [1_250_000, '1,250,000৳'],
    'largest bigint' => [PHP_INT_MAX, '9,223,372,036,854,775,807৳'],
]);

it('reads the grouping from the setting value', function (): void {
    expect(NumberGrouping::from('lakh'))->toBe(NumberGrouping::Lakh)
        ->and(NumberGrouping::from('international'))->toBe(NumberGrouping::International);
});

it('shows Bangla digits when the setting says bangla, commas and sign unchanged', function (): void {
    expect(MoneyFormat::short(Money::of(1_250), DigitStyle::Bangla))->toBe('১,২৫০৳')
        ->and(MoneyFormat::short(Money::of(1_234_567_890), DigitStyle::Bangla))->toBe('১,২৩,৪৫,৬৭,৮৯০৳')
        ->and(MoneyFormat::short(Money::of(1_234_567_890), DigitStyle::Bangla, NumberGrouping::International))->toBe('১,২৩৪,৫৬৭,৮৯০৳')
        ->and(MoneyFormat::short(Money::zero(), DigitStyle::Bangla))->toBe('০৳');
});

it('writes "BDT 1,250" for prose and export headers', function (): void {
    expect(MoneyFormat::prose(Money::of(1_250)))->toBe('BDT 1,250')
        ->and(MoneyFormat::prose(Money::of(1_250_000)))->toBe('BDT 12,50,000')
        ->and(MoneyFormat::prose(Money::of(1_250_000), DigitStyle::Latin, NumberGrouping::International))->toBe('BDT 1,250,000')
        ->and(MoneyFormat::prose(Money::of(499), DigitStyle::Bangla))->toBe('BDT ৪৯৯')
        ->and(MoneyFormat::prose(Money::zero()))->toBe('BDT 0');
});

it('never shows decimals or a space before the sign', function (): void {
    $shown = MoneyFormat::short(Money::of(37));

    expect($shown)->not->toContain('.')
        ->and($shown)->not->toContain(' ')
        ->and($shown)->toEndWith('7৳');
});
