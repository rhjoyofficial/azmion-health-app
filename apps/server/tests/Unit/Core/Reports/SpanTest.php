<?php

declare(strict_types=1);

use App\Core\Reports\Span;
use Carbon\CarbonImmutable;

/* Days of Dhaka, both ends counted (plan-WP-24 decision 2): a number of a day never takes a moment of the day beside it. */

it('begins at midnight of Dhaka and ends where the next day begins', function (): void {
    $span = Span::days('2027-01-30', '2027-02-01');

    expect($span->begins()->toIso8601ZuluString())->toBe('2027-01-29T18:00:00Z')
        ->and($span->ends()->toIso8601ZuluString())->toBe('2027-02-01T18:00:00Z')
        ->and($span->length())->toBe(3)
        ->and($span->each())->toBe(['2027-01-30', '2027-01-31', '2027-02-01'])
        ->and(Span::day('2027-01-30')->each())->toBe(['2027-01-30']);
});

it('refuses a day that does not exist and an end before the beginning', function (string $from, string $to): void {
    expect(fn () => Span::days($from, $to))->toThrow(InvalidArgumentException::class);
})->with([['2027-02-30', '2027-03-01'], ['2027-02-02', '2027-02-01'], ['01.02.2027', '2027-02-03'], ['2027-02-01', '2027-2-3']]);

it('knows whole months that are over, by the clock of Dhaka', function (string $from, string $to, string $now, bool $is): void {
    expect(Span::days($from, $to)->isMonthsThatAreOver(CarbonImmutable::parse($now, 'UTC')))->toBe($is);
})->with([
    'one month' => ['2027-01-01', '2027-01-31', '2027-02-10 00:00:00', true],
    'two months' => ['2027-01-01', '2027-02-28', '2027-03-01 00:00:00', true],
    // 18:00 UTC is midnight in Dhaka.
    'in its last second' => ['2027-01-01', '2027-01-31', '2027-01-31 17:59:59', false],
    'over since a second' => ['2027-01-01', '2027-01-31', '2027-01-31 18:00:01', true],
    'a day missing at the end' => ['2027-01-01', '2027-01-30', '2027-02-10 00:00:00', false],
    'a day missing at the beginning' => ['2027-01-02', '2027-01-31', '2027-02-10 00:00:00', false],
]);

it('names its months', function (): void {
    expect(Span::days('2026-12-01', '2027-02-28')->months())->toBe(['2026-12', '2027-01', '2027-02'])
        ->and(Span::day('2027-01-15')->months())->toBe(['2027-01']);
});
