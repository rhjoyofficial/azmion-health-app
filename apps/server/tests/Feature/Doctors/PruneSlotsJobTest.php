<?php

declare(strict_types=1);

use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Modules\Doctors\Jobs\PruneSlotsJob;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\CalendarFixtures;
use Tests\Support\ScheduleFixtures;

/*
 * What the prune takes and what it never takes (plan-WP-11 decision 37). Now is Friday 15 January 2027, 12:00 in Dhaka.
 */

beforeEach(function (): void {
    $this->seed(SettingDefinitionSeeder::class);
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    $this->doctor = CalendarFixtures::doctor();
});

/** @return list<string> which of these slots are still there */
function wp11d_left(string ...$slotIds): array
{
    return array_values(array_intersect($slotIds, DB::table('slots')->whereIn('id', $slotIds)->pluck('id')->all()));
}

it('takes old free times and withdrawn ones that are over, and nothing else', function (): void {
    $gone = [
        ScheduleFixtures::slot($this->doctor, '2026-10-17 11:00'),
        ScheduleFixtures::slot($this->doctor, '2026-10-01 09:00', 'blocked'),
        ScheduleFixtures::slot($this->doctor, '2027-01-15 11:00', 'void'),
    ];
    $stay = [
        ScheduleFixtures::slot($this->doctor, '2026-10-17 11:30'), // ended 90 days ago, not more
        ScheduleFixtures::slot($this->doctor, '2027-01-14 09:00'),
        ScheduleFixtures::slot($this->doctor, '2027-01-15 11:30', 'void'), // ends now
        ScheduleFixtures::slot($this->doctor, '2027-01-17 09:00', 'void'),
        ScheduleFixtures::slot($this->doctor, '2027-01-17 09:00'),
    ];
    CalendarFixtures::hold($stay[] = ScheduleFixtures::slot($this->doctor, '2026-09-01 09:00'));
    CalendarFixtures::book($stay[] = ScheduleFixtures::slot($this->doctor, '2026-09-01 10:00'));

    PruneSlotsJob::dispatchSync();
    expect(wp11d_left(...$gone, ...$stay))->toBe($stay);

    PruneSlotsJob::dispatchSync();
    expect(wp11d_left(...$stay))->toBe($stay);
});

it('never deletes a slot a booking points at, whatever became of the booking', function (string $status): void {
    $booking = CalendarFixtures::book($slot = ScheduleFixtures::slot($this->doctor, '2026-09-01 09:00'));
    CalendarFixtures::cancel($slot, $booking);
    DB::table('slots')->where('id', $slot)->update(['status' => $status]);
    expect(DB::table('slots')->where('id', $slot)->value('status'))->toBe($status);

    PruneSlotsJob::dispatchSync();
    expect(wp11d_left($slot))->toBe([$slot]);
})->with(['open', 'blocked', 'void']);

it('leaves a batch behind that a booking refuses, says so, and goes on with the next', function (): void {
    $slots = array_map(fn (int $day): string => ScheduleFixtures::slot($this->doctor, "2026-09-0{$day} 09:00"), [1, 2, 3, 4, 5, 6]);
    // Stands in for a booking that came in the instant between the look and the DELETE: the foreign key's own error.
    DB::unprepared("CREATE FUNCTION wp11d_refuse() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN
        IF OLD.id = '{$slots[2]}' THEN RAISE foreign_key_violation; END IF; RETURN OLD; END \$\$;
        CREATE TRIGGER wp11d_refuse BEFORE DELETE ON slots FOR EACH ROW EXECUTE FUNCTION wp11d_refuse();");
    Log::spy();

    (new PruneSlotsJob(batch: 2))->handle($this->clock, app(SettingsService::class));
    expect(wp11d_left(...$slots))->toBe([$slots[2], $slots[3]]);
    Log::shouldHaveReceived('warning')->once()->with('doctors.prune_slots.batch_skipped', ['slots' => 2]);
    Log::shouldHaveReceived('info')->once()->with('doctors.prune_slots', ['free' => 4, 'withdrawn' => 0, 'blocks' => 0]);
});

it('throws any other error of the database', function (): void {
    ScheduleFixtures::slot($this->doctor, '2026-09-01 09:00');
    DB::unprepared("CREATE FUNCTION wp11d_refuse() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'broken'; END \$\$;
        CREATE TRIGGER wp11d_refuse BEFORE DELETE ON slots FOR EACH ROW EXECUTE FUNCTION wp11d_refuse();");
    expect(fn () => PruneSlotsJob::dispatchSync())->toThrow(QueryException::class);
});

it('takes closed blocks of the same age that no slot points at', function (): void {
    $block = fn (int $weekday, ?string $to): string => CalendarFixtures::block($this->doctor, $weekday, '09:00', '10:00', values: ['valid_to' => $to]);
    $gone = $block(1, '2026-10-16');
    $stay = [$block(2, '2026-10-17'), $block(3, null), $used = $block(4, '2026-10-01')];
    $slot = ScheduleFixtures::slot($this->doctor, '2026-10-01 09:00', 'open', $used);
    CalendarFixtures::book($slot);

    PruneSlotsJob::dispatchSync();
    expect(DB::table('schedule_templates')->where('id', $gone)->exists())->toBeFalse()
        ->and(DB::table('schedule_templates')->whereIn('id', $stay)->count())->toBe(3);
});
