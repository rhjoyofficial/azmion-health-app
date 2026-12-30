<?php

declare(strict_types=1);

use App\Core\Time\DigitStyle;
use App\Modules\Prescriptions\Support\DoseAmount;
use App\Modules\Prescriptions\Support\DoseLine;
use App\Modules\Prescriptions\Support\DosePlan;
use Carbon\CarbonImmutable;

/** plan-WP-17 decisions 5, 6 and 37: one function gives the words, the pictures, the days and the reminder of a line. */
function doseLine(array $fields): DoseLine
{
    return DoseLine::fromFields(['kind' => 'marks', 'unit' => 'tablet', ...$fields]);
}

/** One morning tablet, the pattern on top. */
function patternLine(array $fields): DoseLine
{
    return doseLine(['morning' => '1', 'noon' => '0', 'night' => '0', ...$fields]);
}

test('each kind has its sentence in both languages', function (array $fields, string $english, string $bangla): void {
    $plan = new DosePlan;

    expect($plan->sentence(doseLine($fields), 'en'))->toBe($english)
        ->and($plan->sentence(doseLine($fields), 'bn'))->toBe(Normalizer::normalize($bangla, Normalizer::FORM_C));
})->with([
    'marks' => [
        ['morning' => '1', 'noon' => '0', 'night' => '1', 'food' => 'after_food', 'food_minutes' => 30, 'days' => 5],
        '1+0+1. 1 tablet in the morning, 1 tablet at night, 30 minutes after food, for 5 days',
        '1+0+1. সকালে 1টি ট্যাবলেট, রাতে 1টি ট্যাবলেট, খাওয়ার 30 মিনিট পরে, 5 দিন',
    ],
    'every second day' => [
        ['kind' => 'every_days', 'step_days' => 2, 'morning' => '1', 'noon' => '0', 'night' => '0', 'days' => 30, 'times' => 15],
        'Every 2nd day: 1 tablet in the morning, 15 times in 30 days',
        'প্রতি 2 দিনে 1 দিন: সকালে 1টি ট্যাবলেট, 30 দিনে মোট 15 বার',
    ],
    'weekly on two days' => [
        ['kind' => 'weekly', 'week_days' => [4, 1], 'morning' => '1', 'noon' => '0', 'night' => '0', 'days' => 28, 'times' => 8],
        'Only on Monday and Thursday: 1 tablet in the morning, 8 times in 4 weeks',
        'শুধু সোমবার ও বৃহস্পতিবার: সকালে 1টি ট্যাবলেট, 4 সপ্তাহে মোট 8 বার',
    ],
    'monthly' => [
        ['kind' => 'monthly', 'month_day' => 5, 'morning' => '1', 'noon' => '0', 'night' => '0', 'days' => 90, 'times' => 3],
        'Once a month, on the 5th: 1 tablet in the morning, 3 times',
        'মাসে একবার, 5 তারিখে: সকালে 1টি ট্যাবলেট, মোট 3 বার',
    ],
    'every eight hours' => [
        ['kind' => 'every_hours', 'every_hours' => 8, 'amount' => '1', 'days' => 5],
        'Every 8 hours: 1 tablet, for 5 days',
        '8 ঘণ্টা পর পর: 1টি ট্যাবলেট, 5 দিন',
    ],
    'when needed' => [
        ['kind' => 'as_needed', 'every_hours' => 6, 'amount' => '1', 'max_per_day' => '4', 'days' => 3],
        'Only when needed: 1 tablet, at most 4 tablets in one day, at least 6 hours between two, for 3 days',
        'শুধু দরকার হলে: 1টি ট্যাবলেট, এক দিনে সর্বোচ্চ 4টি ট্যাবলেট, দুইবারের মাঝে অন্তত 6 ঘণ্টা, 3 দিন',
    ],
    'once' => [['kind' => 'once', 'amount' => '1'], 'Once: 1 tablet', 'একবার: 1টি ট্যাবলেট'],
    'until the next visit' => [
        ['morning' => '0', 'noon' => '0', 'night' => '1', 'food' => 'bedtime', 'until_next_visit' => true],
        '0+0+1. 1 tablet at night, at bedtime, until the next visit',
        '0+0+1. রাতে 1টি ট্যাবলেট, ঘুমানোর আগে, পরেরবার ডাক্তার দেখানো পর্যন্ত',
    ],
]);

test('a half is a word and no number behind a point, only ml has one', function (): void {
    $plan = new DosePlan;
    $line = doseLine(['morning' => '0.5', 'noon' => '1.5', 'night' => '3.5', 'days' => 7]);

    expect($plan->sentence($line, 'en'))
        ->toBe('half+1 and a half+3 and a half. half a tablet in the morning, 1 and a half tablets at noon, 3 and a half tablets at night, for 7 days')
        ->and($plan->sentence($line, 'bn'))
        ->toBe(Normalizer::normalize('অর্ধেক+দেড়+সাড়ে 3. সকালে অর্ধেক ট্যাবলেট, দুপুরে দেড়টি ট্যাবলেট, রাতে সাড়ে 3টি ট্যাবলেট, 7 দিন', Normalizer::FORM_C))
        ->and($plan->sentence(doseLine(['unit' => 'ml', 'morning' => '2.5', 'noon' => '0.0', 'night' => '10.0', 'days' => 1]), 'en'))
        ->toBe('2.5+0+10. 2.5 ml in the morning, 10 ml at night, for 1 day');
});

test('no sentence of any unit writes "½", "0.5" or a zero behind the point', function (): void {
    foreach (['tablet', 'capsule', 'ml', 'drop', 'puff', 'sachet', 'suppository', 'unit', 'application', 'ampoule'] as $unit) {
        foreach (['en', 'bn'] as $locale) {
            $half = in_array($unit, ['tablet', 'sachet', 'suppository', 'unit'], true) ? '0.5' : '1.0';
            $sentence = (new DosePlan)->sentence(doseLine(['unit' => $unit, 'morning' => $half, 'noon' => '1.0', 'night' => '2.0', 'days' => 3]), $locale);
            expect($sentence)->not->toContain('0.5')->not->toContain('.0')->not->toContain('½')->not->toContain('rx_dose')->not->toContain('{');
        }
    }
});

test('two doses on one day are days of taking and not times', function (): void {
    $line = doseLine(['kind' => 'every_days', 'step_days' => 3, 'morning' => '1', 'noon' => '0', 'night' => '1', 'days' => 30, 'times' => 10]);

    expect((new DosePlan)->sentence($line, 'en'))->toBe('Every 3rd day: 1 tablet in the morning, 1 tablet at night, on 10 days in 30 days');
});

test('the marks stand in front only for a medicine of every day', function (): void {
    $plan = new DosePlan;

    expect($plan->marks(doseLine(['morning' => '1', 'noon' => '0', 'night' => '0.5', 'days' => 3]), 'en'))->toBe('1+0+half')
        ->and($plan->marks(patternLine(['kind' => 'weekly', 'week_days' => [1], 'days' => 7, 'times' => 1]), 'en'))->toBeNull();
});

test('the digits follow the setting, a following line says so', function (): void {
    $line = doseLine(['morning' => '1', 'noon' => '0', 'night' => '1', 'days' => 10]);

    expect((new DosePlan)->sentence($line, 'bn', DigitStyle::Bangla))->toStartWith('১+০+১. ')->toEndWith('১০ দিন')
        ->and((new DosePlan)->sentence($line, 'en', continues: true))->toStartWith('Then: 1+0+1. ');
});

test('the pictures say the same as the sentence', function (): void {
    $plan = new DosePlan;

    expect($plan->pictures(doseLine(['morning' => '1', 'noon' => '0', 'night' => '0.5', 'food' => 'before_food', 'food_minutes' => 30, 'days' => 5])))->toBe([
        ['picture' => 'sunrise', 'amount' => '1'], ['picture' => 'sun', 'amount' => '0'], ['picture' => 'moon', 'amount' => '0.5'],
        ['picture' => 'plate', 'when' => 'before_food'], ['picture' => 'clock_minutes', 'minutes' => 30],
    ])->and($plan->pictures(patternLine(['kind' => 'weekly', 'week_days' => [1, 4], 'days' => 7, 'times' => 2]))[0])->toBe(['picture' => 'week', 'days' => [1, 4]])
        ->and($plan->pictures(patternLine(['kind' => 'every_days', 'step_days' => 2, 'days' => 10, 'times' => 5]))[0])->toBe(['picture' => 'day_strip', 'step' => 2])
        ->and($plan->pictures(patternLine(['kind' => 'monthly', 'month_day' => 5, 'days' => 30, 'times' => 1]))[0])->toBe(['picture' => 'calendar_sheet', 'day' => 5])
        ->and($plan->pictures(doseLine(['kind' => 'every_hours', 'every_hours' => 8, 'amount' => '1', 'days' => 5])))
        ->toBe([['picture' => 'clock_hours', 'hours' => 8], ['picture' => 'amount', 'amount' => '1']])
        ->and($plan->pictures(doseLine(['kind' => 'as_needed', 'amount' => '1', 'max_per_day' => '4', 'days' => 5])))
        ->toBe([['picture' => 'word_as_needed'], ['picture' => 'amount', 'amount' => '1'], ['picture' => 'at_most', 'amount' => '4']])
        ->and($plan->pictures(doseLine(['kind' => 'once', 'amount' => '2'])))->toBe([['picture' => 'word_once'], ['picture' => 'amount', 'amount' => '2']]);
});

test('from every first day of one year the number of days of taking is the number that was printed', function (array $fields, int $times, callable $fits): void {
    $plan = new DosePlan;
    $line = patternLine($fields);
    for ($begins = CarbonImmutable::parse('2027-01-01', 'UTC'); $begins->year === 2027; $begins = $begins->addDay()) {
        $first = $begins->format('Y-m-d');
        $days = $plan->days($line, $first);
        expect($days)->toHaveCount($times)
            ->and($days[0] >= $first)->toBeTrue()
            ->and(end($days))->toBe($plan->lastDay($line, $first));
        foreach ($days as $i => $day) {
            expect($fits(CarbonImmutable::parse($day, 'UTC'), $begins))->toBeTrue()
                ->and($plan->isOn($line, $first, $day))->toBeTrue()
                ->and($plan->nextAfter($line, $first, $day))->toBe($days[$i + 1] ?? null);
        }
        // The day before the first and the day after the last are none.
        expect($plan->isOn($line, $first, $begins->subDay()->format('Y-m-d')))->toBeFalse()
            ->and($plan->isOn($line, $first, CarbonImmutable::parse((string) $plan->lastDay($line, $first), 'UTC')->addDays(400)->format('Y-m-d')))->toBeFalse();
    }
})->with([
    'every day' => [['days' => 5], 5, fn (CarbonImmutable $day, CarbonImmutable $begins): bool => $begins->diffInDays($day) < 5],
    'every second day' => [
        ['kind' => 'every_days', 'step_days' => 2, 'days' => 29, 'times' => 15], 15,
        fn (CarbonImmutable $day, CarbonImmutable $begins): bool => (int) $begins->diffInDays($day) % 2 === 0,
    ],
    'weekly on two days' => [
        ['kind' => 'weekly', 'week_days' => [1, 4], 'days' => 28, 'times' => 8], 8,
        fn (CarbonImmutable $day): bool => in_array($day->format('D'), ['Mon', 'Thu'], true),
    ],
    'on the 5th, 3 times' => [
        ['kind' => 'monthly', 'month_day' => 5, 'days' => 90, 'times' => 3], 3, fn (CarbonImmutable $day): bool => $day->format('d') === '05',
    ],
    'on the 28th, over February' => [
        ['kind' => 'monthly', 'month_day' => 28, 'days' => 60, 'times' => 2], 2, fn (CarbonImmutable $day): bool => $day->format('d') === '28',
    ],
]);

test('every 48 hours is every second day', function (): void {
    $line = doseLine(['kind' => 'every_hours', 'every_hours' => 48, 'amount' => '1', 'days' => 6]);

    expect((new DosePlan)->days($line, '2027-02-27'))->toBe(['2027-02-27', '2027-03-01', '2027-03-03'])
        ->and((new DosePlan)->reminder($line))->toBe(['step_days' => 2, 'week_days' => null, 'month_day' => null, 'minutes_before' => 0]);
});

/** @param  list<DoseLine>  $course */
function courseByDay(array $course, string $begins): array
{
    $plan = new DosePlan;
    $sum = [];
    foreach ($course as $line) {
        foreach ($plan->days($line, $begins) as $day) {
            $sum[$day] = ($sum[$day] ?? 0) + (int) $line->morning + (int) $line->noon + (int) $line->night;
        }
        $begins = (string) $plan->followsOn($line, $begins);
    }

    return array_map(DoseAmount::text(...), $sum);
}

test('a course of three steps gives 4 five times, 2 five times, 1 five times, and moves as one', function (string $first): void {
    $steps = array_map(static fn (string $amount): DoseLine => patternLine(['morning' => $amount, 'days' => 5]), ['4', '2', '1']);
    $byDay = courseByDay($steps, $first);
    $expected = [];
    foreach ([...array_fill(0, 5, '4'), ...array_fill(0, 5, '2'), ...array_fill(0, 5, '1')] as $ahead => $amount) {
        $expected[CarbonImmutable::parse($first, 'UTC')->addDays($ahead)->format('Y-m-d')] = $amount;
    }

    expect($byDay)->toBe($expected);
})->with(['2027-01-01', '2027-02-25', '2027-12-28']);

test('weekly steps never fall on one week together', function (): void {
    $steps = array_map(static fn (string $amount): DoseLine => patternLine(['kind' => 'weekly', 'week_days' => [3], 'morning' => $amount, 'days' => 14, 'times' => 2]), ['4', '2', '1']);
    foreach (['2027-01-01', '2027-01-06', '2027-01-07'] as $first) {
        expect(array_values(courseByDay($steps, $first)))->toBe(['4', '4', '2', '2', '1', '1'])
            ->and(array_unique(array_map(static fn (string $day): string => CarbonImmutable::parse($day, 'UTC')->format('D'), array_keys(courseByDay($steps, $first)))))->toBe(['Wed']);
    }
});

test('nothing rings for "when needed", "once" and every 5 hours', function (): void {
    $plan = new DosePlan;

    expect($plan->reminder(doseLine(['kind' => 'as_needed', 'amount' => '1', 'max_per_day' => '4', 'days' => 5])))->toBeNull()
        ->and($plan->reminder(doseLine(['kind' => 'once', 'amount' => '1'])))->toBeNull()
        ->and($plan->reminder(doseLine(['kind' => 'every_hours', 'every_hours' => 5, 'amount' => '1', 'days' => 5])))->toBeNull()
        ->and($plan->timesOfDay(doseLine(['kind' => 'every_hours', 'every_hours' => 5, 'amount' => '1', 'days' => 5]), ['08:00', '14:00', '21:00']))->toBe([]);
});

test('the times of a day: only the marks with an amount, and the hours from the first dose on', function (): void {
    $plan = new DosePlan;
    $times = ['08:00', '14:00', '21:00'];

    expect($plan->timesOfDay(doseLine(['morning' => '1', 'noon' => '0', 'night' => '0.5', 'days' => 5]), $times))->toBe(['08:00', '21:00'])
        ->and($plan->timesOfDay(doseLine(['kind' => 'every_hours', 'every_hours' => 8, 'amount' => '1', 'days' => 5]), $times, '10:30'))->toBe(['02:30', '10:30', '18:30'])
        ->and($plan->timesOfDay(doseLine(['kind' => 'every_hours', 'every_hours' => 72, 'amount' => '1', 'days' => 9]), $times))->toBe(['08:00'])
        ->and($plan->reminder(doseLine(['morning' => '1', 'noon' => '0', 'night' => '0', 'food' => 'before_food', 'food_minutes' => 30, 'days' => 5]))['minutes_before'])->toBe(30)
        ->and($plan->reminder(doseLine(['morning' => '1', 'noon' => '0', 'night' => '0', 'food' => 'after_food', 'food_minutes' => 30, 'days' => 5]))['minutes_before'])->toBe(0);
});

test('until the next visit runs to that day and has no end without one', function (): void {
    $line = patternLine(['until_next_visit' => true]);
    $plan = new DosePlan;

    expect($plan->days($line, '2027-01-01', '2027-01-04'))->toBe(['2027-01-01', '2027-01-02', '2027-01-03', '2027-01-04'])
        ->and($plan->lastDay($line, '2027-01-01'))->toBeNull()
        ->and($plan->followsOn($line, '2027-01-01'))->toBeNull();
});

test('the pharmacy gets the number of tablets for the whole course, halves rounded up', function (array $fields, ?int $pieces): void {
    expect((new DosePlan)->piecesToSell(doseLine($fields)))->toBe($pieces);
})->with([
    [['morning' => '1', 'noon' => '0', 'night' => '1', 'days' => 5], 10],
    [['morning' => '0.5', 'noon' => '0', 'night' => '0', 'days' => 5], 3],
    [['kind' => 'weekly', 'week_days' => [1, 4], 'morning' => '1', 'noon' => '0', 'night' => '0', 'days' => 28, 'times' => 8], 8],
    [['kind' => 'every_hours', 'every_hours' => 8, 'amount' => '1', 'days' => 5], 15],
    [['kind' => 'every_hours', 'every_hours' => 48, 'amount' => '1', 'days' => 6], 3],
    [['kind' => 'every_hours', 'every_hours' => 5, 'amount' => '1', 'days' => 5], null],
    [['kind' => 'once', 'amount' => '2'], 2],
    [['kind' => 'as_needed', 'amount' => '1', 'max_per_day' => '4', 'days' => 5], null],
    [['unit' => 'ml', 'morning' => '5', 'noon' => '0', 'night' => '5', 'days' => 5], null],
    [['morning' => '1', 'noon' => '0', 'night' => '0', 'until_next_visit' => true], null],
]);

test('the fields come back as they were', function (): void {
    $line = doseLine(['kind' => 'weekly', 'week_days' => [1, 4], 'morning' => '0.5', 'noon' => '0', 'night' => '0', 'days' => 28, 'times' => 8]);

    expect(DoseLine::fromFields($line->fields()))->toEqual($line)
        ->and(fn () => DoseAmount::tenths('1.25'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => DoseAmount::tenths('-1'))->toThrow(InvalidArgumentException::class);
});
