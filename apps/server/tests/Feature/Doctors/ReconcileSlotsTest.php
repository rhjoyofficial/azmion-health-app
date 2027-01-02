<?php

declare(strict_types=1);

use App\Core\Ids\SystemActor;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\CalendarFixtures;

/*
 * The one writer of slots (plan-WP-11 decisions 34 to 36). Now is Friday 15 January 2027, 12:00 in Dhaka; Sunday is the 17th.
 * What happens when a hold runs at the same time is in Wp11RaceTest.
 */

beforeEach(function (): void {
    $this->seed(SettingDefinitionSeeder::class);
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    $this->doctor = CalendarFixtures::doctor();
});

function wp11cReconcile(string $doctorId, ?string $from = null, ?string $to = null): array
{
    return DB::transaction(fn (): array => app(ReconcileSlots::class)->handle($doctorId, $from, $to));
}

/** The doctor works on Sundays 09:00 to 11:00; the slots are there; gives the slot of Sunday 10:00. */
function wp11cSunday(string $doctorId): string
{
    CalendarFixtures::block($doctorId, 7, '09:00', '11:00');
    wp11cReconcile($doctorId);

    return CalendarFixtures::slotAt($doctorId, '2027-01-17 10:00');
}

it('makes the slots of the horizon: today + 30 days + 1, with speciality, modes and block written on each', function (): void {
    $block = CalendarFixtures::block($this->doctor, 7, '09:00', '10:00');
    CalendarFixtures::everyDay($this->doctor, '20:00', '20:30');
    $changes = wp11cReconcile($this->doctor);

    $all = CalendarFixtures::starts($this->doctor);
    expect($changes)->toBe(['kept' => [], 'made' => count($all), 'withdrawn' => 0, 'blocked' => 0, 'reopened' => 0])
        ->and($all[0])->toBe('2027-01-15 20:00')
        ->and(end($all))->toBe('2027-02-15 20:00')
        ->and(CalendarFixtures::starts($this->doctor, '2027-01-17'))->toBe(['09:00', '09:30', '20:00']);

    $slot = DB::table('slots')->where('id', CalendarFixtures::slotAt($this->doctor, '2027-01-17 09:30'))->first();
    $calendar = DB::table('doctor_calendars')->where('doctor_id', $this->doctor)->first();
    expect($slot->generated_from_template_id)->toBe($block)
        ->and($slot->speciality_id)->toBe(CalendarFixtures::primary($this->doctor))
        ->and($slot->modes)->toBe('{audio,video}')
        ->and($slot->release_to)->toBe('open')
        ->and($calendar->generated_through)->toBe('2027-02-15')
        ->and($calendar->reconciled_at)->toStartWith('2027-01-15 06:00:00')
        ->and($calendar->version)->toBe(0);
});

it('changes nothing the second time', function (): void {
    wp11cSunday($this->doctor);
    $before = DB::table('slots')->where('doctor_id', $this->doctor)->orderBy('id')->get()->all();

    expect(wp11cReconcile($this->doctor))->toBe(['kept' => [], 'made' => 0, 'withdrawn' => 0, 'blocked' => 0, 'reopened' => 0])
        ->and(DB::table('slots')->where('doctor_id', $this->doctor)->orderBy('id')->get()->all())->toEqual($before);
});

it('writes no slot row when nothing changed, and still lists every taken time that does not fit', function (): void {
    CalendarFixtures::hold($slot = wp11cSunday($this->doctor));
    CalendarFixtures::exception($this->doctor, 'leave', '2027-01-17 10:00', '2027-01-17 10:30');
    CalendarFixtures::hold(CalendarFixtures::slotAt($this->doctor, '2027-01-24 09:00'));
    $kept = wp11cReconcile($this->doctor)['kept'];
    expect(array_column($kept, 'release_to', 'id'))->toBe([$slot => 'void']);

    // xmin is the transaction that wrote the row, ctid its place on disk: any UPDATE gives it another place.
    $versions = fn (): array => DB::table('slots')->where('doctor_id', $this->doctor)->orderBy('id')->selectRaw('id, xmin::text, ctid::text')->get()->all();
    $before = $versions();
    $again = DB::transaction(fn (): array => wp11cReconcile($this->doctor));

    expect($versions())->toEqual($before)
        ->and($again)->toEqual(['kept' => $kept, 'made' => 0, 'withdrawn' => 0, 'blocked' => 0, 'reopened' => 0]);
});

it('voids and remakes the free slots of a block whose length, modes or speciality changed', function (Closure $edit, array $starts, string $modes): void {
    wp11cSunday($this->doctor);
    $edit($this->doctor);
    $changes = wp11cReconcile($this->doctor);

    expect(CalendarFixtures::starts($this->doctor, '2027-01-17'))->toBe($starts)
        ->and(CalendarFixtures::starts($this->doctor, '2027-01-17', 'void'))->toBe(['09:00', '09:30', '10:00', '10:30'])
        ->and($changes['made'])->toBeGreaterThan(0)->and($changes['withdrawn'])->toBeGreaterThan(0)
        ->and(DB::table('slots')->where('doctor_id', $this->doctor)->where('status', 'open')->distinct()->pluck('modes')->all())->toBe([$modes]);
})->with([
    'length' => [fn (string $doctor) => DB::table('schedule_templates')->where('doctor_id', $doctor)->update(['slot_minutes' => 60]), ['09:00', '10:00'], '{audio,video}'],
    'modes' => [fn (string $doctor) => DB::table('schedule_templates')->where('doctor_id', $doctor)->update(['modes' => '{audio}']), ['09:00', '09:30', '10:00', '10:30'], '{audio}'],
    'speciality' => [function (string $doctor): void {
        CalendarFixtures::fee($speciality = CalendarFixtures::speciality(), 'video');
        DB::table('doctor_specialities')->insert(['doctor_id' => $doctor, 'speciality_id' => $speciality, 'is_primary' => false]);
        DB::table('schedule_templates')->where('doctor_id', $doctor)->update(['speciality_id' => $speciality]);
    }, ['09:00', '09:30', '10:00', '10:30'], '{video}'],
]);

it('reads the modes as a set: the same modes in another order are the same slot', function (): void {
    $slot = wp11cSunday($this->doctor);
    DB::table('slots')->where('doctor_id', $this->doctor)->update(['modes' => '{video,audio}']);
    CalendarFixtures::hold($slot);

    expect(wp11cReconcile($this->doctor))->toBe(['kept' => [], 'made' => 0, 'withdrawn' => 0, 'blocked' => 0, 'reopened' => 0]);
});

it('gives a slot only the modes that have a price, and opens it when the first price comes', function (): void {
    $doctor = CalendarFixtures::doctor(priced: false);
    CalendarFixtures::block($doctor, 7, '09:00', '09:30');
    wp11cReconcile($doctor);
    expect(CalendarFixtures::starts($doctor))->toBe([]);

    CalendarFixtures::fee(CalendarFixtures::primary($doctor), 'video');
    wp11cReconcile($doctor);
    expect(DB::table('slots')->where('id', CalendarFixtures::slotAt($doctor, '2027-01-17 09:00'))->value('modes'))->toBe('{video}');
});

it('offers nothing in a speciality that is switched off, keeps what patients took, and offers it again when it is on', function (): void {
    CalendarFixtures::fee($skin = CalendarFixtures::speciality(), 'video');
    DB::table('doctor_specialities')->insert(['doctor_id' => $this->doctor, 'speciality_id' => $skin, 'is_primary' => false]);
    CalendarFixtures::block($this->doctor, 7, '09:00', '10:00');
    CalendarFixtures::block($this->doctor, 7, '14:00', '15:00', values: ['speciality_id' => $skin]);
    CalendarFixtures::exception($this->doctor, 'extra_hours', '2027-01-17 20:00', '2027-01-17 21:00', ['speciality_id' => $skin]);
    wp11cReconcile($this->doctor);
    $all = ['09:00', '09:30', '14:00', '14:30', '20:00', '20:30'];
    expect(CalendarFixtures::starts($this->doctor, '2027-01-17'))->toBe($all);

    CalendarFixtures::hold($held = CalendarFixtures::slotAt($this->doctor, '2027-01-17 14:00'));
    CalendarFixtures::book($booked = CalendarFixtures::slotAt($this->doctor, '2027-01-17 20:30'));
    $promised = [CalendarFixtures::promise($held), CalendarFixtures::promise($booked)];
    DB::table('specialities')->where('id', $skin)->update(['is_active' => false]);
    $changes = wp11cReconcile($this->doctor);

    expect(CalendarFixtures::starts($this->doctor, '2027-01-17'))->toBe(['09:00', '09:30'])
        ->and([CalendarFixtures::promise($held), CalendarFixtures::promise($booked)])->toBe($promised)
        ->and(array_column($changes['kept'], 'release_to', 'id'))->toBe([$held => 'void', $booked => 'void']);

    DB::table('specialities')->where('id', $skin)->update(['is_active' => true]);
    expect(wp11cReconcile($this->doctor)['kept'])->toBe([])
        ->and(CalendarFixtures::starts($this->doctor, '2027-01-17'))->toBe(['09:00', '09:30', '14:30', '20:00'])
        ->and(CalendarFixtures::state($held))->toBe(['held', 'open'])
        ->and(CalendarFixtures::state($booked))->toBe(['booked', 'open']);
});

it('offers nothing in a speciality the doctor does not have, though a block or extra hours name it', function (): void {
    CalendarFixtures::fee($skin = CalendarFixtures::speciality(), 'video');
    CalendarFixtures::block($this->doctor, 7, '09:00', '10:00');
    CalendarFixtures::block($this->doctor, 7, '14:00', '15:00', values: ['speciality_id' => $skin]);
    CalendarFixtures::exception($this->doctor, 'extra_hours', '2027-01-17 20:00', '2027-01-17 21:00', ['speciality_id' => $skin]);
    wp11cReconcile($this->doctor);

    expect(CalendarFixtures::starts($this->doctor, '2027-01-17'))->toBe(['09:00', '09:30']);
});

/*
 * Every path that changes a calendar, against a slot a patient holds and one a patient has booked. Each path makes the slot
 * of Sunday 10:00 unwanted, or the doctor not bookable; the third value is what the slot becomes when the patient lets go.
 */
$paths = [
    'the plan is saved with other hours' => [function (string $doctor): void {
        DB::table('schedule_templates')->where('doctor_id', $doctor)->delete();
        CalendarFixtures::block($doctor, 7, '14:00', '16:00');
    }, 'void'],
    'the consult gets longer' => [fn (string $doctor) => DB::table('schedule_templates')->where('doctor_id', $doctor)->update(['slot_minutes' => 40]), 'void'],
    'the block loses a mode' => [fn (string $doctor) => DB::table('schedule_templates')->where('doctor_id', $doctor)->update(['modes' => '{audio}']), 'void'],
    'the block gets another speciality' => [function (string $doctor): void {
        CalendarFixtures::fee($speciality = CalendarFixtures::speciality(), 'video');
        DB::table('doctor_specialities')->insert(['doctor_id' => $doctor, 'speciality_id' => $speciality, 'is_primary' => false]);
        DB::table('schedule_templates')->where('doctor_id', $doctor)->update(['speciality_id' => $speciality]);
    }, 'void'],
    'the primary speciality changes' => [function (string $doctor): void {
        CalendarFixtures::fee($speciality = CalendarFixtures::speciality(), 'video');
        DB::table('doctor_specialities')->where('doctor_id', $doctor)->update(['speciality_id' => $speciality]);
    }, 'void'],
    'a price ends' => [fn (string $doctor) => DB::table('fee_schedules')->where('speciality_id', CalendarFixtures::primary($doctor))->update(['valid_to' => '2027-01-15 05:00+00']), 'void'],
    'a leave' => [fn (string $doctor) => CalendarFixtures::exception($doctor, 'leave', '2027-01-17 10:29', '2027-01-20 00:00'), 'void'],
    'a break' => [fn (string $doctor) => CalendarFixtures::exception($doctor, 'break', '2027-01-17 10:00', '2027-01-17 10:30'), 'void'],
    'a staff block' => [fn (string $doctor) => CalendarFixtures::exception($doctor, 'blocked', '2027-01-16 23:00', '2027-01-17 12:00'), 'void'],
    'the registration ends earlier' => [fn (string $doctor) => DB::table('doctor_credentials')->where('doctor_id', $doctor)->update(['expires_on' => '2027-01-16']), 'void'],
    'the registration is taken away' => [fn (string $doctor) => DB::table('doctor_credentials')->where('doctor_id', $doctor)->update(['status' => 'rejected', 'check_note' => 'The number is not in the register.']), 'void'],
    'the doctor left' => [function (string $doctor): void {
        DB::table('schedule_templates')->where('doctor_id', $doctor)->delete();
        DB::table('doctors')->where('id', $doctor)->update(['status' => 'left', 'is_bookable' => false]);
    }, 'void'],
    'a suspension' => [fn (string $doctor) => DB::table('doctors')->where('id', $doctor)->update(['status' => 'suspended', 'is_bookable' => false]), 'blocked'],
    'hiding' => [fn (string $doctor) => DB::table('doctors')->where('id', $doctor)->update(['is_hidden' => true, 'is_bookable' => false]), 'blocked'],
];

it('never moves, voids or shortens a time a patient holds', function (Closure $path, string $release) {
    $slot = wp11cSunday($this->doctor);
    CalendarFixtures::hold($slot);
    $promised = CalendarFixtures::promise($slot);
    $path($this->doctor);
    $changes = wp11cReconcile($this->doctor);

    expect(CalendarFixtures::promise($slot))->toBe($promised)
        ->and(CalendarFixtures::state($slot))->toBe(['held', $release])
        ->and(array_column($changes['kept'], 'release_to', 'id'))->toBe([$slot => $release]);

    CalendarFixtures::release($slot);
    expect(CalendarFixtures::state($slot)[0])->toBe($release);
})->with($paths);

it('never moves, voids or shortens a time a patient has booked', function (Closure $path, string $release) {
    $slot = wp11cSunday($this->doctor);
    $booking = CalendarFixtures::book($slot);
    $promised = CalendarFixtures::promise($slot);
    $path($this->doctor);
    $changes = wp11cReconcile($this->doctor);

    expect(CalendarFixtures::promise($slot))->toBe($promised)
        ->and(CalendarFixtures::state($slot))->toBe(['booked', $release])
        ->and($changes['kept'])->toHaveCount(1)
        ->and($changes['kept'][0]['status'])->toBe('booked')
        ->and($changes['kept'][0]['starts_at']->toIso8601ZuluString())->toBe('2027-01-17T04:00:00Z')
        ->and($changes['kept'][0]['ends_at']->toIso8601ZuluString())->toBe('2027-01-17T04:30:00Z');

    CalendarFixtures::cancel($slot, $booking);
    expect(CalendarFixtures::state($slot)[0])->toBe($release);
})->with($paths);

it('withdraws the free times of that Sunday on every one of those paths', function (Closure $path, string $release) {
    $slot = wp11cSunday($this->doctor);
    $path($this->doctor);
    wp11cReconcile($this->doctor);

    expect(CalendarFixtures::state($slot))->toBe([$release, $release]);
})->with($paths);

it('keeps a taken extra-hours time when the extra hours are removed', function (string $take): void {
    $extra = CalendarFixtures::exception($this->doctor, 'extra_hours', '2027-01-17 23:30', '2027-01-18 01:00');
    wp11cReconcile($this->doctor);
    expect(CalendarFixtures::starts($this->doctor))->toBe(['2027-01-17 23:30', '2027-01-18 00:00', '2027-01-18 00:30']);

    $slot = CalendarFixtures::slotAt($this->doctor, '2027-01-18 00:00');
    CalendarFixtures::{$take}($slot);
    $promised = CalendarFixtures::promise($slot);
    DB::table('schedule_exceptions')->where('id', $extra)->delete();
    wp11cReconcile($this->doctor);

    expect(CalendarFixtures::promise($slot))->toBe($promised)
        ->and(CalendarFixtures::state($slot)[1])->toBe('void')
        ->and(CalendarFixtures::starts($this->doctor))->toBe([]);
})->with(['hold', 'book']);

it('opens a slot again that was held through a suspension and let go after it', function (): void {
    $slot = wp11cSunday($this->doctor);
    CalendarFixtures::hold($slot);
    DB::table('doctors')->where('id', $this->doctor)->update(['status' => 'suspended', 'is_bookable' => false]);
    expect(wp11cReconcile($this->doctor)['blocked'])->toBeGreaterThan(0);

    CalendarFixtures::release($slot);
    expect(CalendarFixtures::state($slot)[0])->toBe('blocked');

    DB::table('doctors')->where('id', $this->doctor)->update(['status' => 'approved', 'is_bookable' => true]);
    expect(wp11cReconcile($this->doctor)['reopened'])->toBeGreaterThan(0)
        ->and(CalendarFixtures::state($slot))->toBe(['open', 'open'])
        ->and(CalendarFixtures::starts($this->doctor, status: 'blocked'))->toBe([]);
});

it('takes the mark off again when the hours come back while the slot is held', function (): void {
    $slot = wp11cSunday($this->doctor);
    CalendarFixtures::hold($slot);
    DB::table('schedule_templates')->where('doctor_id', $this->doctor)->update(['valid_to' => '2027-01-16']);
    wp11cReconcile($this->doctor);
    expect(CalendarFixtures::state($slot))->toBe(['held', 'void']);

    DB::table('schedule_templates')->where('doctor_id', $this->doctor)->update(['valid_to' => null]);
    expect(wp11cReconcile($this->doctor)['kept'])->toBe([])
        ->and(CalendarFixtures::state($slot))->toBe(['held', 'open']);
    CalendarFixtures::release($slot);
    expect(CalendarFixtures::state($slot))->toBe(['open', 'open']);
});

it('makes no time over a kept slot of the old grid, and fills it once that slot is void', function (): void {
    $slot = wp11cSunday($this->doctor);
    CalendarFixtures::hold($slot);
    DB::table('schedule_templates')->where('doctor_id', $this->doctor)->update(['slot_minutes' => 40]);
    wp11cReconcile($this->doctor);
    // 09:40 to 10:20 and 10:20 to 11:00 would touch the held 10:00 to 10:30.
    expect(CalendarFixtures::starts($this->doctor, '2027-01-17'))->toBe(['09:00']);

    CalendarFixtures::release($slot);
    wp11cReconcile($this->doctor);
    expect(CalendarFixtures::starts($this->doctor, '2027-01-17'))->toBe(['09:00', '09:40', '10:20']);
});

it('leaves alone what has started: today\'s past times and the past days', function (): void {
    CalendarFixtures::everyDay($this->doctor, '11:00', '14:00');
    $this->clock->set('2027-01-14 00:00:00');
    wp11cReconcile($this->doctor);
    $running = CalendarFixtures::slotAt($this->doctor, '2027-01-15 12:00');
    CalendarFixtures::hold($running);

    $this->clock->set('2027-01-15 06:00:00'); // 12:00 in Dhaka: that slot starts now
    DB::table('schedule_templates')->where('doctor_id', $this->doctor)->delete();
    $changes = wp11cReconcile($this->doctor);

    expect($changes['kept'])->toBe([])
        ->and(CalendarFixtures::state($running))->toBe(['held', 'open'])
        ->and(CalendarFixtures::starts($this->doctor, '2027-01-14'))->toHaveCount(6)
        ->and(CalendarFixtures::starts($this->doctor, '2027-01-15'))->toBe(['11:00', '11:30'])
        ->and(CalendarFixtures::starts($this->doctor))->toHaveCount(8);
});

it('ends the slots with the registration and adds the days a later end date opens', function (): void {
    CalendarFixtures::everyDay($this->doctor, '09:00', '09:30');
    $credential = DB::table('doctor_credentials')->where('doctor_id', $this->doctor);
    $credential->update(['expires_on' => '2027-01-20']);
    wp11cReconcile($this->doctor);
    expect(CalendarFixtures::starts($this->doctor))->toBe(['2027-01-16 09:00', '2027-01-17 09:00', '2027-01-18 09:00', '2027-01-19 09:00', '2027-01-20 09:00']);

    $credential->update(['expires_on' => '2027-01-22']);
    expect(wp11cReconcile($this->doctor))->toBe(['kept' => [], 'made' => 2, 'withdrawn' => 0, 'blocked' => 0, 'reopened' => 0]);
});

it('reaches the slots of a longer horizon after the setting is lowered', function (): void {
    CalendarFixtures::everyDay($this->doctor, '09:00', '09:30');
    wp11cReconcile($this->doctor);
    // Held while the day could still be booked; since plan-WP-12 decision 13 a time beyond the setting cannot be held.
    expect(CalendarFixtures::hold($far = CalendarFixtures::slotAt($this->doctor, '2027-02-10 09:00')))->toBe(1);
    $settings = app(SettingsService::class)->asSystem();
    $settings->set('booking.max_days_ahead', 7, SettingScope::global(), 'test');
    $settings->set('slots.generate_ahead_days', 7, SettingScope::global(), 'test');

    // The times that exist stay as they are, and none is called "outside the hours".
    expect(wp11cReconcile($this->doctor))->toBe(['kept' => [], 'made' => 0, 'withdrawn' => 0, 'blocked' => 0, 'reopened' => 0])
        ->and(DB::table('doctor_calendars')->where('doctor_id', $this->doctor)->value('generated_through'))->toBe('2027-01-23');

    DB::table('doctors')->where('id', $this->doctor)->update(['status' => 'suspended', 'is_bookable' => false]);
    wp11cReconcile($this->doctor);
    expect(CalendarFixtures::starts($this->doctor))->toBe([])
        ->and(CalendarFixtures::state($far))->toBe(['held', 'blocked']);
});

it('touches only the days it is given, and then leaves the horizon mark alone', function (): void {
    CalendarFixtures::everyDay($this->doctor, '09:00', '09:30');
    wp11cReconcile($this->doctor, '2027-01-18', '2027-01-19');

    expect(CalendarFixtures::starts($this->doctor))->toBe(['2027-01-18 09:00', '2027-01-19 09:00'])
        ->and(DB::table('doctor_calendars')->where('doctor_id', $this->doctor)->value('generated_through'))->toBeNull();
});

it('leaves the hours of a live shift out, and gives them back when it is cancelled', function (): void {
    wp11cSunday($this->doctor);
    $shift = CalendarFixtures::shift([$this->doctor], '2027-01-17 09:45', '2027-01-17 13:00');
    expect(wp11cReconcile($this->doctor)['withdrawn'])->toBe(3)
        ->and(CalendarFixtures::starts($this->doctor, '2027-01-17'))->toBe(['09:00']);

    DB::table('duty_shifts')->where('id', $shift)->update(['status' => 'cancelled', 'cancelled_at' => DB::raw('now()'), 'cancelled_by' => SystemActor::ID]);
    expect(wp11cReconcile($this->doctor)['made'])->toBe(3)
        ->and(CalendarFixtures::starts($this->doctor, '2027-01-17'))->toBe(['09:00', '09:30', '10:00', '10:30']);
});

it('cleans up a slot that was let go inside a live shift and stands blocked: void, or free again after the shift', function (bool $cancelled, string $ends): void {
    $slot = wp11cSunday($this->doctor);
    $shift = CalendarFixtures::shift([$this->doctor], '2027-01-17 09:30', '2027-01-17 13:00');
    // What the database writes for a release inside a live shift (R10 a).
    DB::table('slots')->where('id', $slot)->update(['status' => 'blocked']);
    if ($cancelled) {
        DB::table('duty_shifts')->where('id', $shift)->update(['status' => 'cancelled', 'cancelled_at' => DB::raw('now()'), 'cancelled_by' => SystemActor::ID]);
    }
    wp11cReconcile($this->doctor);

    expect(CalendarFixtures::state($slot))->toBe([$ends, $ends]);
})->with(['the shift stands' => [false, 'void'], 'the shift is cancelled' => [true, 'open']]);

it('takes the calendar lock itself and refuses to run outside a transaction', function (): void {
    $before = DB::table('doctor_calendars')->where('doctor_id', $this->doctor)->value('lock_seq') ?? -1;
    wp11cReconcile($this->doctor);
    expect(DB::table('doctor_calendars')->where('doctor_id', $this->doctor)->value('lock_seq'))->toBeGreaterThan($before);

    CalendarFixtures::withoutTransaction(fn () => expect(fn () => app(ReconcileSlots::class)->handle($this->doctor))->toThrow(LogicException::class));
});

it('asks the database the same small number of questions for a month of slots as for one', function (): void {
    $queries = function (string $doctorId): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        wp11cReconcile($doctorId);

        return count(DB::getQueryLog());
    };
    CalendarFixtures::block($one = CalendarFixtures::doctor(), 7, '09:00', '09:30');
    CalendarFixtures::everyDay($this->doctor, '00:00', '24:00', 15);
    $queries($one); // the setting is in the cache from here on

    expect($queries($this->doctor))->toBe($queries($one))->toBeLessThanOrEqual(11)
        ->and(count(CalendarFixtures::starts($this->doctor)))->toBeGreaterThan(2_900);
});
