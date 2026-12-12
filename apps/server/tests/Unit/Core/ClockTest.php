<?php

declare(strict_types=1);

use App\Core\Time\Clock;
use App\Core\Time\SystemClock;
use App\Core\Time\TestClock;
use Illuminate\Support\Facades\Date;

it('gives the real time in UTC by default', function (): void {
    expect(app(Clock::class))->toBeInstanceOf(SystemClock::class)
        ->and(app(Clock::class)->now()->tzName)->toBe('UTC');
});

it('lets a test set and move time, and moves Laravel dates with it', function (): void {
    $clock = TestClock::install('2027-03-31 23:59:00');

    expect(app(Clock::class)->now()->toIso8601String())->toBe('2027-03-31T23:59:00+00:00');

    $clock->advance('2 minutes');

    expect(app(Clock::class)->now()->toIso8601String())->toBe('2027-04-01T00:01:00+00:00')
        ->and(Date::now()->toIso8601String())->toBe('2027-04-01T00:01:00+00:00');
});

it('reads a local-looking time as UTC, never as Dhaka', function (): void {
    expect(TestClock::install('2027-01-01 00:00:00')->now()->utc()->hour)->toBe(0);
});
