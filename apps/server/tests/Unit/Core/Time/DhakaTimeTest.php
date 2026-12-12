<?php

declare(strict_types=1);

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Core\Time\TestClock;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

function utcMoment(string $at): CarbonImmutable
{
    return CarbonImmutable::parse($at, 'UTC');
}

describe('UTC to Dhaka for display', function (): void {
    it('moves UTC 18:00 to Dhaka 00:00 of the next day', function (): void {
        $dhaka = DhakaTime::toDhaka(utcMoment('2027-01-15 18:00:00'));

        expect($dhaka->format('Y-m-d H:i:s'))->toBe('2027-01-16 00:00:00')
            ->and($dhaka->tzName)->toBe('Asia/Dhaka')
            ->and($dhaka->getTimestamp())->toBe(utcMoment('2027-01-15 18:00:00')->getTimestamp());
    });

    it('keeps UTC 17:59:59 on the same Dhaka day', function (): void {
        expect(DhakaTime::toDhaka(utcMoment('2027-01-15 17:59:59'))->format('Y-m-d H:i:s'))->toBe('2027-01-15 23:59:59');
    });

    it('gives the Dhaka calendar date on both sides of Dhaka midnight', function (): void {
        expect(DhakaTime::date(utcMoment('2027-01-15 17:59:59')))->toBe('2027-01-15')
            ->and(DhakaTime::date(utcMoment('2027-01-15 18:00:00')))->toBe('2027-01-16')
            ->and(DhakaTime::date(utcMoment('2026-12-31 18:00:00')))->toBe('2027-01-01');
    });

    it('works from a moment in any zone and never changes the caller\'s object', function (): void {
        $london = Carbon::parse('2027-06-01 19:30:00', 'Europe/London'); // 18:30 UTC (summer time)

        expect(DhakaTime::toDhaka($london)->format('Y-m-d H:i'))->toBe('2027-06-02 00:30')
            ->and($london->tzName)->toBe('Europe/London')
            ->and($london->format('H:i'))->toBe('19:30');
    });
});

describe('Dhaka wall clock to UTC for storage', function (): void {
    it('reads a Dhaka time and stores it in UTC', function (string $wallClock, string $utc): void {
        $stored = DhakaTime::fromDhaka($wallClock);

        expect($stored->tzName)->toBe('UTC')
            ->and($stored->format('Y-m-d H:i:s'))->toBe($utc);
    })->with([
        'Dhaka midnight is UTC 18:00 the day before' => ['2027-01-16 00:00', '2027-01-15 18:00:00'],
        'with seconds' => ['2027-01-16 05:59:59', '2027-01-15 23:59:59'],
        'Dhaka 06:00 is UTC midnight' => ['2027-01-16 06:00', '2027-01-16 00:00:00'],
        'new year in Dhaka' => ['2027-01-01 00:00', '2026-12-31 18:00:00'],
        'a leap day' => ['2028-02-29 12:00', '2028-02-29 06:00:00'],
    ]);

    it('round-trips with toDhaka', function (): void {
        $stored = DhakaTime::fromDhaka('2027-03-26 21:15:00');

        expect(DhakaTime::toDhaka($stored)->format('Y-m-d H:i:s'))->toBe('2027-03-26 21:15:00');
    });

    it('refuses anything that is not an exact Dhaka wall-clock time', function (string $input): void {
        DhakaTime::fromDhaka($input);
    })->with([
        'a day that does not exist' => '2027-02-30 10:00',
        'not a leap year' => '2027-02-29 10:00',
        'hour 24' => '2027-01-15 24:00',
        'minute 60' => '2027-01-15 10:60',
        'display format, not input format' => '15/01/2027 10:00',
        'date only' => '2027-01-15',
        'trailing zone' => '2027-01-15 10:00+06:00',
        'no leading zeros' => '2027-1-5 9:00',
        'empty' => '',
    ])->throws(InvalidArgumentException::class);
});

describe('start and end of a Dhaka day, in UTC', function (): void {
    it('bounds a Dhaka date: 00:00 Dhaka up to (not including) the next 00:00 Dhaka', function (): void {
        expect(DhakaTime::dayStart('2027-01-16')->toIso8601String())->toBe('2027-01-15T18:00:00+00:00')
            ->and(DhakaTime::dayEnd('2027-01-16')->toIso8601String())->toBe('2027-01-16T18:00:00+00:00')
            ->and(DhakaTime::dayStart('2027-01-16')->tzName)->toBe('UTC');
    });

    it('puts a moment at Dhaka midnight in the new day, and one second before in the old day', function (): void {
        expect(DhakaTime::dayStart(utcMoment('2027-01-15 18:00:00'))->toIso8601String())->toBe('2027-01-15T18:00:00+00:00')
            ->and(DhakaTime::dayStart(utcMoment('2027-01-15 17:59:59'))->toIso8601String())->toBe('2027-01-14T18:00:00+00:00')
            ->and(DhakaTime::dayEnd(utcMoment('2027-01-15 17:59:59'))->toIso8601String())->toBe('2027-01-15T18:00:00+00:00');
    });

    it('crosses the year end', function (): void {
        expect(DhakaTime::dayStart('2027-01-01')->toIso8601String())->toBe('2026-12-31T18:00:00+00:00')
            ->and(DhakaTime::dayEnd('2026-12-31')->toIso8601String())->toBe('2026-12-31T18:00:00+00:00');
    });

    it('leaves no gap and no overlap between days across a leap year', function (): void {
        $day = CarbonImmutable::parse('2028-01-01', 'UTC');
        for ($i = 0; $i < 366; $i++) {
            $date = $day->addDays($i)->format('Y-m-d');
            $next = $day->addDays($i + 1)->format('Y-m-d');

            expect(DhakaTime::dayEnd($date)->equalTo(DhakaTime::dayStart($next)))->toBeTrue($date)
                ->and(DhakaTime::dayStart($date)->diffInSeconds(DhakaTime::dayEnd($date)))->toEqual(86_400);
        }
    });

    it('gives a daily job yesterday\'s Dhaka day from the Clock', function (): void {
        // 06:00 UTC = 12:00 Dhaka on 15 Jan, so yesterday in Dhaka is 14 Jan.
        TestClock::install('2027-01-15 06:00:00');
        $yesterday = DhakaTime::date(app(Clock::class)->now()->subDay());

        expect($yesterday)->toBe('2027-01-14')
            ->and(DhakaTime::dayStart($yesterday)->toIso8601String())->toBe('2027-01-13T18:00:00+00:00')
            ->and(DhakaTime::dayEnd($yesterday)->toIso8601String())->toBe('2027-01-14T18:00:00+00:00');
    });

    it('treats UTC 18:00 to 23:59 as the NEXT Dhaka day for a daily job', function (): void {
        // 20:00 UTC on 15 Jan is already 02:00 on 16 Jan in Dhaka: "today" is 16 Jan.
        TestClock::install('2027-01-15 20:00:00');

        expect(DhakaTime::date(app(Clock::class)->now()))->toBe('2027-01-16');
    });

    it('refuses a date that is not YYYY-MM-DD or does not exist', function (string $input): void {
        DhakaTime::dayStart($input);
    })->with(['2027-02-30', '2027-1-5', '16/01/2027', '2027-01-16 00:00', ''])
        ->throws(InvalidArgumentException::class);
});
