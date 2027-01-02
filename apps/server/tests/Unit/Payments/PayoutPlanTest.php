<?php

declare(strict_types=1);

use App\Modules\Payments\Support\PayoutPlan;

/* The days of the payout plan (plan-WP-24 decision 13). 7 January 2027 is a Thursday, the first of its month. */

it('finds the last day of the plan that has come', function (string $schedule, ?string $firstBatch, string $today, string $day): void {
    expect(PayoutPlan::last($today, $schedule, 4, $firstBatch))->toBe($day);
})->with([
    'weekly, on the day' => ['weekly', null, '2027-01-14', '2027-01-14'],
    'weekly, the day after' => ['weekly', null, '2027-01-15', '2027-01-14'],
    'weekly, the day before' => ['weekly', null, '2027-01-13', '2027-01-07'],
    'every second week, before there was a batch' => ['fortnightly', null, '2027-01-14', '2027-01-14'],
    'every second week, the week after the first batch' => ['fortnightly', '2027-01-07', '2027-01-14', '2027-01-07'],
    'every second week, two weeks after it' => ['fortnightly', '2027-01-07', '2027-01-21', '2027-01-21'],
    'every second week, the first batch was a day late' => ['fortnightly', '2027-01-08', '2027-01-21', '2027-01-21'],
    'every second week, over a year' => ['fortnightly', '2025-12-25', '2027-01-07', '2027-01-07'],
    'monthly, on the first such weekday' => ['monthly', null, '2027-01-07', '2027-01-07'],
    'monthly, a week later' => ['monthly', null, '2027-01-14', '2027-01-07'],
    'monthly, before it' => ['monthly', null, '2027-02-03', '2027-01-07'],
    'monthly, the first of the month is one' => ['monthly', null, '2027-04-01', '2027-04-01'],
]);

it('knows Sunday as the seventh day', function (): void {
    expect(PayoutPlan::last('2027-01-16', 'weekly', 7, null))->toBe('2027-01-10')->and(PayoutPlan::last('2027-01-17', 'weekly', 7, null))->toBe('2027-01-17');
});
