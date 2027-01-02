<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Ids\SystemActor;
use App\Core\Time\TestClock;
use App\Modules\Doctors\Support\ShiftLock;
use Illuminate\Support\Facades\DB;
use Tests\Support\CalendarFixtures;

/*
 * The steps before every write to a shift (plan-WP-11 decision 41). The member who comes in between the first and the second
 * read is planted here by a listener; with two real connections it is race 36 of Wp11RaceTest.
 */

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    $this->doctor = CalendarFixtures::doctor();
    $this->shift = CalendarFixtures::shift([$this->doctor], '2027-01-17 09:00', '2027-01-17 13:00');
    // Asked as the Action asks that changes the calendar: inside its transaction. The one of the test does not count.
    DB::beginTransaction();
});

/** @return list<string> */
function wp11cMembers(string $shiftId): array
{
    return DB::table('duty_shift_members')->where('duty_shift_id', $shiftId)->orderBy('doctor_id')->pluck('doctor_id')->all();
}

it('locks the calendars of all members and of who joins, in id order, before the shift row', function (): void {
    $joining = CalendarFixtures::doctor();
    $version = ETag::of('duty_shifts', $this->shift);
    $all = [...wp11cMembers($this->shift), $joining];
    sort($all);

    DB::enableQueryLog();
    $members = ShiftLock::take($this->shift, $version, [$joining]);
    $steps = array_values(array_filter(array_map(fn (array $query): ?string => match (true) {
        str_contains($query['query'], 'doctor_calendars') => $query['bindings'][0],
        str_contains($query['query'], 'UPDATE "duty_shifts"') => 'the shift row',
        default => null,
    }, DB::getQueryLog())));

    expect($steps)->toBe([...$all, 'the shift row'])
        ->and($members)->toBe(wp11cMembers($this->shift));
});

it('refuses an old version, and an edit after a member change that touched the shift', function (): void {
    $page = ETag::of('duty_shifts', $this->shift);
    expect(fn () => ShiftLock::take($this->shift, null))->toThrow(StaleWrite::class);

    ShiftLock::take($this->shift, $page);
    CalendarFixtures::seat($this->shift, CalendarFixtures::doctor());
    ShiftLock::touch($this->shift);
    expect(fn () => ShiftLock::take($this->shift, $page))->toThrow(StaleWrite::class);
});

it('refuses when the members read under the locks are not the ones the locks were taken for', function (): void {
    $late = CalendarFixtures::doctor();
    $page = ETag::of('duty_shifts', $this->shift);
    // Comes in after the first read, and forgets to touch the shift.
    $planted = false;
    DB::listen(function ($query) use (&$planted, $late): void {
        if (! $planted && str_contains($query->sql, 'doctor_calendars')) {
            $planted = true;
            CalendarFixtures::seat($this->shift, $late);
        }
    });

    expect(fn () => ShiftLock::take($this->shift, $page))->toThrow(StaleWrite::class)
        ->and($planted)->toBeTrue();
});

it('takes the two calendars and the shift row for a swap, with no version, and says who is on it now', function (): void {
    $to = CalendarFixtures::doctor();
    expect(ShiftLock::takeForSwap($this->shift, $this->doctor, $to))->toBe(wp11cMembers($this->shift))
        ->and(fn () => ShiftLock::takeForSwap('00000000-0000-7000-8000-000000000000', $this->doctor, $to))->toThrow(StaleWrite::class);
});

it('locks every shift that has not ended on which a doctor sits, in id order', function (): void {
    $running = CalendarFixtures::shift([$this->doctor], '2027-01-15 12:00', '2027-01-15 13:00');
    $draft = CalendarFixtures::shift([$this->doctor], '2027-01-18 09:00', '2027-01-18 13:00', published: false);
    CalendarFixtures::shift([$this->doctor], '2027-01-14 09:00', '2027-01-15 12:00');
    $cancelled = CalendarFixtures::shift([$this->doctor], '2027-01-19 09:00', '2027-01-19 13:00', published: false);
    DB::table('duty_shifts')->where('id', $cancelled)->update(['status' => 'cancelled', 'cancelled_at' => DB::raw('now()'), 'cancelled_by' => SystemActor::ID]);
    CalendarFixtures::shift([CalendarFixtures::doctor()], '2027-01-18 09:00', '2027-01-18 13:00');

    expect(ShiftLock::takeSeatsOf($this->doctor))->toBe([$this->shift, $running, $draft]);
});
