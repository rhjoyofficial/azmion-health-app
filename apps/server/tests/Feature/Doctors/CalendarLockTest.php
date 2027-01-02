<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Modules\Doctors\Support\CalendarLock;
use Illuminate\Support\Facades\DB;
use Tests\Support\CalendarFixtures;

/*
 * The meeting row of a doctor's calendar (plan-WP-11 decision 31). That two writers really wait for each other is shown with
 * two connections in Wp11RaceTest.
 */

beforeEach(function (): void {
    // Asked as the Action asks that changes the calendar: inside its transaction. The one of the test does not count.
    DB::beginTransaction();
});

function wp11cCalendar(string $doctorId): object
{
    return DB::table('doctor_calendars')->where('doctor_id', $doctorId)->first();
}

it('is a real write: it makes the row when there is none and raises the lock number every time, not the version', function (): void {
    $doctorId = CalendarFixtures::doctor();
    DB::table('doctor_calendars')->where('doctor_id', $doctorId)->delete();

    expect(CalendarLock::take($doctorId))->toBe(0)
        ->and(CalendarLock::take($doctorId))->toBe(0)
        ->and(wp11cCalendar($doctorId)->lock_seq)->toBe(1)
        ->and(CalendarLock::raise($doctorId))->toBe(1)
        ->and(CalendarLock::take($doctorId))->toBe(1);
});

it('takes several calendars in id order, each once, whatever order they are named in', function (): void {
    $ids = [CalendarFixtures::doctor(), CalendarFixtures::doctor(), CalendarFixtures::doctor()];
    foreach ($ids as $id) {
        CalendarLock::take($id);
    }

    DB::enableQueryLog();
    $locked = CalendarLock::takeAll([$ids[2], strtoupper($ids[0]), $ids[1], $ids[0]]);
    $asked = array_map(fn (array $query): string => $query['bindings'][0], DB::getQueryLog());

    expect($locked)->toBe($ids)->and($asked)->toBe($ids);
});

it('refuses a page that is not the latest, and anything that is not a version', function (): void {
    $doctorId = CalendarFixtures::doctor();
    CalendarLock::take($doctorId);
    CalendarLock::raise($doctorId);

    foreach (['1', '"1"', 'W/"1"', ' 1 '] as $sent) {
        expect(CalendarLock::check($doctorId, $sent))->toBe(1);
    }
    foreach (['0', '2', '', null, '*', '-1', '1, 2', '01x', '99999999999999999999'] as $sent) {
        expect(fn () => CalendarLock::check($doctorId, $sent))->toThrow(StaleWrite::class);
    }
});

it('works only inside a transaction, where the lock lives', function (): void {
    CalendarFixtures::withoutTransaction(function (): void {
        $nobody = '00000000-0000-7000-8000-000000000000';
        expect(fn () => CalendarLock::take($nobody))->toThrow(LogicException::class)
            ->and(fn () => CalendarLock::raise($nobody))->toThrow(LogicException::class);
    });
});
