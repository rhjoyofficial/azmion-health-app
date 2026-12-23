<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\Accounts\Support\DeletionDates;
use Carbon\CarbonImmutable;
use Tests\Support\AccessFixtures;

/*
 * Every date of the wait (plan-WP-08 decisions 33 and 51): the day we name is the last full day to come back, in Dhaka.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
});

it('gives the end of the Dhaka day of the accept plus the wait', function (string $accepted, string $last): void {
    expect(app(DeletionDates::class)->eraseAfter(CarbonImmutable::parse($accepted, 'UTC'))->utc()->format('Y-m-d H:i:s.u'))->toBe($last);
})->with([
    'in the morning' => ['2027-01-15 06:00:00', '2027-03-16 17:59:59.000000'],
    'one second before midnight in Dhaka' => ['2027-01-15 17:59:59', '2027-03-16 17:59:59.000000'],
    'midnight in Dhaka: the next day' => ['2027-01-15 18:00:00', '2027-03-17 17:59:59.000000'],
    'over a month of 28 days and a year' => ['2026-12-31 20:15:00', '2027-03-02 17:59:59.000000'],
]);

it('reads the wait from the setting at the accept, and nowhere else', function (): void {
    app(SettingsService::class)->asSystem()->set('data_rights.deletion_wait_days', 14, SettingScope::global(), 'Shorter wait in this test');

    expect(app(DeletionDates::class)->eraseAfter(CarbonImmutable::parse('2027-01-15 06:00:00', 'UTC'))->format('Y-m-d'))->toBe('2027-01-29');
});

it('makes the last notice due 7 days before the end, and gives 7 full days after it was sent', function (): void {
    $dates = app(DeletionDates::class);
    $end = CarbonImmutable::parse('2027-03-16 17:59:59', 'UTC');

    expect(DeletionDates::LAST_NOTICE_DAYS)->toBe(7)
        ->and($dates->noticeFrom($end)->utc()->format('Y-m-d H:i:s'))->toBe('2027-03-09 17:59:59')
        // On time or early: the date stays; it never moves to an earlier day.
        ->and($dates->afterNotice($end, CarbonImmutable::parse('2027-03-09 05:00:00', 'UTC'))->utc()->format('Y-m-d H:i:s'))->toBe('2027-03-16 17:59:59')
        ->and($dates->afterNotice($end, CarbonImmutable::parse('2027-02-01 05:00:00', 'UTC'))->utc()->format('Y-m-d H:i:s'))->toBe('2027-03-16 17:59:59')
        // Late: the end of the seventh day after sending.
        ->and($dates->afterNotice($end, CarbonImmutable::parse('2027-03-09 18:30:00', 'UTC'))->utc()->format('Y-m-d H:i:s'))->toBe('2027-03-17 17:59:59')
        ->and($dates->afterNotice($end, CarbonImmutable::parse('2027-05-01 05:00:00', 'UTC'))->utc()->format('Y-m-d H:i:s'))->toBe('2027-05-08 17:59:59');
});
