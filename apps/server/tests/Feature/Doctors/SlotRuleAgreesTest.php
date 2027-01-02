<?php

declare(strict_types=1);

use App\Core\Time\DhakaTime;
use App\Core\Time\TestClock;
use App\Modules\Doctors\Support\SlotMath;
use App\Modules\Doctors\Support\SlotRule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Support\CalendarFixtures;

/*
 * The slot rule in SQL and its twin in PHP give the same slots for the same rows (plan-WP-11 decision 33): on many made-up
 * plans from a fixed seed, and on the two days of 2009 on which the clock in Dhaka changed (decision 38).
 */

beforeEach(function (): void {
    // Asked as the Action asks that changes the calendar: inside its transaction. The one of the test does not count.
    DB::beginTransaction();
});

/** @return list<string> what SlotRule put into its table */
function wp11cBySql(string $doctorId, string $from, string $to, CarbonImmutable $now): array
{
    $count = SlotRule::wanted($doctorId, $from, $to, $now);
    $rows = DB::table(SlotRule::TABLE)->orderBy('starts_at')->get()->map(fn (object $row): string => implode(' ', [
        CarbonImmutable::parse($row->starts_at)->utc()->format('Y-m-d H:i:s.u'), CarbonImmutable::parse($row->ends_at)->utc()->format('H:i:s.u'),
        trim($row->modes, '{}'), $row->speciality_id, $row->template_id ?? 'extra',
    ]))->all();
    expect($rows)->toHaveCount($count);

    return $rows;
}

/** @return list<string> */
function wp11cByPhp(string $doctorId, string $from, string $to, CarbonImmutable $now): array
{
    return array_map(fn (array $slot): string => implode(' ', [
        $slot['starts_at']->format('Y-m-d H:i:s.u'), $slot['ends_at']->format('H:i:s.u'),
        implode(',', $slot['modes']), $slot['speciality_id'], $slot['template_id'] ?? 'extra',
    ]), SlotMath::wanted(CalendarFixtures::plan($doctorId), $from, $to, $now));
}

/** Writes a plan nobody would think of: blocks, leaves over midnight, extra hours, shifts, prices that come and go. */
function wp11cRandomDoctor(Randomizer $random, CarbonImmutable $now): string
{
    $pick = fn (array $from): mixed => $from[$random->getInt(0, count($from) - 1)];
    $today = DhakaTime::toDhaka($now)->startOfDay();
    $wall = fn (int $minutesFromToday): string => $today->addMinutes($minutesFromToday)->format('Y-m-d H:i');

    $doctorId = CalendarFixtures::doctor($today->addDays($pick([1, 5, 9, 400, 400, 400]))->format('Y-m-d'), priced: false);
    $primary = CalendarFixtures::primary($doctorId);
    $second = CalendarFixtures::speciality();
    foreach ([$primary, $second] as $specialityId) {
        foreach (['video', 'audio'] as $mode) {
            if ($random->getInt(1, 10) <= 9) {
                CalendarFixtures::fee($specialityId, $mode, [
                    'doctor_id' => $pick([null, null, $doctorId]),
                    'booking_kind' => $pick(['scheduled', 'scheduled', 'scheduled', 'instant']),
                    'valid_to' => $pick([null, null, null, $now->subMinute(), $now->addDay()]),
                ]);
            }
        }
    }
    foreach (range(1, 7) as $weekday) {
        // Up to two blocks a day, the second always after the first.
        $from = $random->getInt(0, 160) * 5;
        for ($n = $random->getInt(1, 2); $n > 0 && $from < 1440; $n--) {
            $minutes = $pick([5, 10, 15, 20, 45]);
            $length = min($random->getInt(2, 16), intdiv(1440 - $from, $minutes)) * $minutes;
            if ($length === 0) {
                break;
            }
            CalendarFixtures::block($doctorId, $weekday, sprintf('%02d:%02d', intdiv($from, 60), $from % 60), sprintf('%02d:%02d', intdiv($from + $length, 60), ($from + $length) % 60), $minutes, [
                'modes' => $pick(['{video}', '{audio}', '{audio,video}', '{video,audio}']),
                'speciality_id' => $pick([null, null, $second]),
                'valid_from' => $today->addDays($pick([-30, -30, 2]))->format('Y-m-d'),
                'valid_to' => $pick([null, null, $today->addDays(5)->format('Y-m-d')]),
            ]);
            $from += $length + $random->getInt(0, 30) * 5;
        }
    }
    for ($n = $random->getInt(0, 4); $n > 0; $n--) {
        $start = $random->getInt(-600, 9 * 1440);
        CalendarFixtures::exception($doctorId, $pick(['leave', 'break', 'blocked']), $wall($start), $wall($start + $pick([1, 45, 600, 2000])));
    }
    // Extra hours never overlap each other (the database refuses that): one per third day.
    foreach ([0, 3, 6] as $day) {
        if ($random->getInt(0, 1) === 1) {
            $start = $day * 1440 + $random->getInt(0, 287) * 5;
            $minutes = $pick([5, 15, 30]);
            CalendarFixtures::exception($doctorId, 'extra_hours', $wall($start), $wall($start + $random->getInt(1, 10) * $minutes), [
                'slot_minutes' => $minutes, 'modes' => $pick(['{video}', '{audio,video}']), 'speciality_id' => $pick([null, $second]),
            ]);
        }
    }
    // Shifts on days of their own, published or not.
    foreach ([1, 4] as $day) {
        if ($random->getInt(0, 1) === 1) {
            $start = $day * 1440 + $random->getInt(0, 1439);
            CalendarFixtures::shift([$doctorId], $wall($start), $wall($start + 360), published: $random->getInt(0, 3) > 0);
        }
    }
    if ($random->getInt(1, 4) === 1) {
        DB::table('specialities')->where('id', $pick([$primary, $second, $second]))->update(['is_active' => false]);
    }
    // Now and then the second speciality is not the doctor's own; asked last, so the plans before it stay as they were.
    if ($random->getInt(1, 4) > 1) {
        DB::table('doctor_specialities')->insert(['doctor_id' => $doctorId, 'speciality_id' => $second, 'is_primary' => false]);
    }

    return $doctorId;
}

it('gives the same slots in SQL and in PHP on made-up plans', function (int $seed): void {
    $random = new Randomizer(new Mt19937($seed));
    $now = CarbonImmutable::parse('2027-01-15 00:00:00', 'UTC')->addSeconds($random->getInt(0, 86_400 * 3))->addMicroseconds($random->getInt(0, 999_999));
    TestClock::install($now);

    $slots = 0;
    for ($n = 0; $n < 10; $n++) {
        $doctorId = wp11cRandomDoctor($random, $now);
        $from = DhakaTime::toDhaka($now)->addDays($random->getInt(-1, 2))->format('Y-m-d');
        $to = DhakaTime::toDhaka($now)->addDays($random->getInt(2, 12))->format('Y-m-d');

        $bySql = wp11cBySql($doctorId, $from, $to, $now);
        expect($bySql)->toBe(wp11cByPhp($doctorId, $from, $to, $now), "seed {$seed}, plan {$n}");
        $slots += count($bySql);
    }
    // The plans are worth comparing: not ten empty ones.
    expect($slots)->toBeGreaterThan(50);
})->with(range(1, 12));

it('agrees on the night the clock jumped forward and on the night it went back', function (string $clock, string $from, string $to, array $starts): void {
    $now = TestClock::install($clock)->now();
    $doctorId = CalendarFixtures::doctor();
    CalendarFixtures::everyDay($doctorId, '22:00', '24:00');
    CalendarFixtures::everyDay($doctorId, '00:00', '01:00');

    $bySql = wp11cBySql($doctorId, $from, $to, $now);
    expect($bySql)->toBe(wp11cByPhp($doctorId, $from, $to, $now))
        ->and(array_map(fn (string $row): string => substr($row, 11, 5), $bySql))->toBe($starts);
})->with([
    // In UTC. 19 June 2009 23:00 became 24:00: 23:00 and 23:30 fall on Saturday's 00:00 and 00:30, one of each pair stays.
    'forward' => ['2009-06-19 06:00:00', '2009-06-19', '2009-06-20', ['16:00', '16:30', '17:00', '17:30', '15:00', '15:30', '16:00', '16:30']],
    // 31 December 2009 24:00 became 23:00: the second 23:00 counts.
    'back' => ['2009-12-31 06:00:00', '2009-12-31', '2010-01-01', ['15:00', '15:30', '17:00', '17:30', '18:00', '18:30', '16:00', '16:30', '17:00', '17:30']],
]);

it('fills its table for one doctor at a time and only inside a transaction', function (): void {
    $now = TestClock::install()->now();
    [$one, $two] = [CalendarFixtures::doctor(), CalendarFixtures::doctor()];
    CalendarFixtures::everyDay($one, '09:00', '10:00');
    CalendarFixtures::everyDay($two, '14:00', '14:30');

    expect(SlotRule::wanted($one, '2027-01-17', '2027-01-17', $now))->toBe(2)
        ->and(SlotRule::wanted($two, '2027-01-17', '2027-01-17', $now))->toBe(1)
        ->and(DB::table(SlotRule::TABLE)->count())->toBe(1);

    CalendarFixtures::withoutTransaction(fn () => expect(fn () => SlotRule::wanted($one, '2027-01-17', '2027-01-17', $now))->toThrow(LogicException::class));
});
