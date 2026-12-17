<?php

declare(strict_types=1);

use App\Core\Money\Money;
use App\Core\Money\MoneyFormat;
use App\Core\Money\NumberGrouping;
use App\Core\Time\DateFormat;
use App\Core\Time\DigitStyle;
use Carbon\CarbonImmutable;

// The same case file as resources/js/kit/i18n/format-parity.test.ts (plan-WP-06 decision 18).
function uiFormatCases(): array
{
    return json_decode((string) file_get_contents(base_path('tests/Fixtures/format-cases.json')), true, flags: JSON_THROW_ON_ERROR);
}

it('reads a case file with enough cases of each kind (an empty file must not pass)', function (): void {
    $cases = uiFormatCases();

    expect(count($cases['money']))->toBeGreaterThanOrEqual(10)
        ->and(count($cases['number']))->toBeGreaterThanOrEqual(5)
        ->and(count($cases['moment']))->toBeGreaterThanOrEqual(6);
});

it('formats money exactly as the case file says', function (): void {
    foreach (uiFormatCases()['money'] as $case) {
        expect(MoneyFormat::short(Money::of($case['taka']), DigitStyle::from($case['digits']), NumberGrouping::from($case['grouping'])))
            ->toBe($case['out']);
    }
});

it('formats whole numbers exactly as the case file says (sign, grouping, digits)', function (): void {
    foreach (uiFormatCases()['number'] as $case) {
        $value = $case['value'];
        $text = ($value < 0 ? '-' : '').NumberGrouping::from($case['grouping'])->apply((string) abs($value));

        expect(DigitStyle::from($case['digits'])->apply($text))->toBe($case['out']);
    }
});

it('formats moments in Dhaka time exactly as the case file says', function (): void {
    foreach (uiFormatCases()['moment'] as $case) {
        $moment = CarbonImmutable::parse($case['utc']);
        $digits = DigitStyle::from($case['digits']);

        expect(DateFormat::date($moment, $digits))->toBe($case['date'])
            ->and(DateFormat::time($moment, $digits))->toBe($case['time'])
            ->and(DateFormat::dateTime($moment, $digits))->toBe($case['dateTime']);
    }
});
