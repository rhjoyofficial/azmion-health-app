<?php

declare(strict_types=1);

use App\Core\Time\DateFormat;
use App\Core\Time\DigitStyle;
use Carbon\CarbonImmutable;

it('shows the date as DD/MM/YYYY in Dhaka, not in UTC', function (string $utc, string $expected): void {
    expect(DateFormat::date(CarbonImmutable::parse($utc, 'UTC')))->toBe($expected);
})->with([
    'UTC 17:59:59 is still the same Dhaka day' => ['2027-01-15 17:59:59', '15/01/2027'],
    'UTC 18:00 is Dhaka midnight, the next day' => ['2027-01-15 18:00:00', '16/01/2027'],
    'new year arrives six hours early in Dhaka' => ['2026-12-31 18:00:00', '01/01/2027'],
    'day and month keep their leading zero' => ['2027-03-04 03:00:00', '04/03/2027'],
]);

it('shows the time on a 12-hour clock with am and pm in Dhaka', function (string $utc, string $expected): void {
    expect(DateFormat::time(CarbonImmutable::parse($utc, 'UTC')))->toBe($expected);
})->with([
    'Dhaka midnight' => ['2027-01-15 18:00:00', '12:00 am'],
    'one minute before Dhaka midnight' => ['2027-01-15 17:59:00', '11:59 pm'],
    'Dhaka noon' => ['2027-01-15 06:00:00', '12:00 pm'],
    'morning, no leading zero on the hour' => ['2027-01-15 02:05:00', '8:05 am'],
    'evening' => ['2027-01-15 14:05:00', '8:05 pm'],
]);

it('shows date and time together', function (): void {
    expect(DateFormat::dateTime(CarbonImmutable::parse('2027-01-15 14:05:00', 'UTC')))->toBe('15/01/2027 8:05 pm')
        ->and(DateFormat::dateTime(CarbonImmutable::parse('2027-01-15 18:30:00', 'UTC')))->toBe('16/01/2027 12:30 am');
});

it('shows Bangla digits when the setting says bangla, am and pm stay English', function (): void {
    $moment = CarbonImmutable::parse('2027-01-15 14:05:00', 'UTC');

    expect(DateFormat::date($moment, DigitStyle::Bangla))->toBe('১৫/০১/২০২৭')
        ->and(DateFormat::time($moment, DigitStyle::Bangla))->toBe('৮:০৫ pm')
        ->and(DateFormat::dateTime($moment, DigitStyle::Bangla))->toBe('১৫/০১/২০২৭ ৮:০৫ pm');
});

it('keeps am and pm in English even when the app speaks Bangla', function (): void {
    app()->setLocale('bn');
    CarbonImmutable::setLocale('bn');

    try {
        expect(DateFormat::time(CarbonImmutable::parse('2027-01-15 14:05:00', 'UTC')))->toBe('8:05 pm');
    } finally {
        CarbonImmutable::setLocale('en');
        app()->setLocale('en');
    }
});
