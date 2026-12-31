<?php

declare(strict_types=1);

use App\Core\Reports\Sight;
use App\Core\Time\TestClock;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\NoShowRecord;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Vault\Models\CriticalAlert;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ReportFixtures as R;

/* The report of the consults (plan-WP-24 decisions 6, 7, 9 and 10). */

beforeEach(function (): void {
    app()->setLocale('en');
    TestClock::install('2027-01-20 06:00:00');
    AccessFixtures::boot('2027-01-20 06:00:00');
});

it('is whole for operations and admins, sums for the medical lead and the approver, and for nobody else', function (string $role, ?Sight $sight): void {
    expect(R::report('consults')->sight(AccessFixtures::staff([$role])))->toBe($sight);
})->with([['OPS', Sight::Rows], ['ADM', Sight::Rows], ['ML', Sight::Sums], ['APR', Sight::Sums], ['FIN', null], ['CE', null]]);

it('has a row for each consult, each missed one and each cancelled one, on its own day', function (): void {
    $skin = Speciality::factory()->create(['name_en' => 'Skin']);
    $doctor = Doctor::factory()->create(['full_name' => 'Dr. Salma Akter']);
    $done = R::done(1, '2027-01-14T18:00:00Z', $doctor->id, ['speciality_id' => $skin->id, 'mode' => 'audio', 'kind' => 'follow_up']);
    $missed = NoShowRecord::factory()->create(['detected_at' => '2027-01-15T05:00:00Z', 'party' => 'doctor']);
    NoShowRecord::factory()->create(['detected_at' => '2027-01-15T05:00:00Z', 'overridden_at' => '2027-01-15T06:00:00Z', 'overridden_by' => AccessFixtures::staff()->id, 'override_reason' => 'The line of the doctor was down']);
    $gone = Booking::factory()->create(['status' => 'cancelled', 'cancelled_at' => '2027-01-15T07:00:00Z', 'cancelled_by' => null]);
    // The day before and the day after.
    R::done(1, '2027-01-14T17:59:59Z');
    Booking::factory()->create(['status' => 'cancelled', 'cancelled_at' => '2027-01-15T18:00:00Z', 'cancelled_by' => null]);

    $read = R::read('consults', AccessFixtures::staff(['OPS']), '2027-01-15', '2027-01-15');

    R::holds('consults', $read);
    expect(array_column($read['rows'], 'booking'))->toBe([
        Booking::query()->whereKey($done?->booking_id)->value('number'), Booking::query()->whereKey($missed->booking_id)->value('number'), $gone->number,
    ])
        ->and($read['rows'][0])->toMatchArray(['day' => '2027-01-15', 'field' => 'Skin', 'doctor' => 'Dr. Salma Akter', 'mode' => 'Audio', 'kind' => 'Follow-up', 'outcome' => 'Done', 'wait' => 60, 'length' => 600])
        ->and($read['rows'][1])->toMatchArray(['outcome' => 'Doctor did not come', 'wait' => null, 'length' => null])
        ->and($read['rows'][2])->toMatchArray(['outcome' => 'Cancelled by itself'])
        ->and($read['sums'])->toBe(['done' => 1, 'patient_absent' => 0, 'doctor_absent' => 1, 'cancelled' => 1, 'alert_not_held' => 0, 'wait' => 60, 'length' => 600]);
});

it('gives a call after an alert that was not held a line of its own, and no cancellation to the doctor', function (): void {
    $booked = static fn (array $with): Booking => Booking::factory()->create(['cancelled_at' => '2027-01-15T07:00:00Z', 'status' => 'cancelled', ...$with]);
    $doctor = Doctor::factory()->create();
    $call = $booked(['kind' => 'alert_followup', 'slot_id' => null, 'critical_alert_id' => CriticalAlert::factory(), 'fee_taka' => 0, 'doctor_id' => $doctor->id, 'cancelled_by' => $doctor->user_id]);
    $booked(['cancelled_by' => null]);
    $staff = AccessFixtures::staff(['OPS']);

    $read = R::read('consults', $staff, '2027-01-15', '2027-01-15');
    R::holds('consults', $read);
    expect(array_column($read['rows'], 'outcome', 'booking')[$call->number])->toBe('Call after an alert, not held')
        ->and($read['sums'])->toMatchArray(['cancelled' => 1, 'alert_not_held' => 1]);

    $calls = R::read('consults', $staff, '2027-01-15', '2027-01-15', ['kind' => 'alert_followup']);
    R::holds('consults', $calls);
    expect($calls['sums'])->toMatchArray(['cancelled' => 0, 'alert_not_held' => 1]);
});

it('is narrowed by speciality, way and kind, and its sums with it', function (): void {
    $skin = Speciality::factory()->create();
    R::done(2, '2027-01-15T05:00:00Z', null, ['speciality_id' => $skin->id, 'mode' => 'audio', 'kind' => 'scheduled']);
    R::done(3, '2027-01-15T06:00:00Z', null, ['mode' => 'video', 'kind' => 'scheduled']);
    $staff = AccessFixtures::staff(['OPS']);

    foreach ([[['field' => $skin->id], 2], [['mode' => 'video'], 3], [['mode' => 'video', 'field' => $skin->id], 0], [['kind' => 'scheduled'], 5], [['kind' => 'instant'], 0]] as [$only, $many]) {
        $read = R::read('consults', $staff, '2027-01-15', '2027-01-15', $only);
        R::holds('consults', $read);
        expect($read['rows'])->toHaveCount($many)->and($read['sums']['done'])->toBe($many);
    }
});

it('names no patient, no phone and no reason of a visit', function (): void {
    $done = R::done(1, '2027-01-15T05:00:00Z');
    $person = Booking::query()->findOrFail($done?->booking_id)->person_id;
    $name = DB::table('persons')->where('id', $person)->value('display_name');
    $read = json_encode(R::read('consults', AccessFixtures::staff(['ADM']), '2027-01-15', '2027-01-15'), JSON_THROW_ON_ERROR);

    expect($read)->not->toContain((string) $person)->and($name === null || ! str_contains($read, (string) $name))->toBeTrue();
});

it('gives sums a row for each month and speciality, without the small ones', function (): void {
    [$skin, $heart, $eye] = Speciality::factory()->count(3)->sequence(['name_en' => 'A skin'], ['name_en' => 'B heart'], ['name_en' => 'C eye'])->create()->all();
    R::done(6, '2026-12-10T05:00:00Z', null, ['speciality_id' => $skin->id]);
    R::done(8, '2026-12-10T06:00:00Z', null, ['speciality_id' => $heart->id]);
    R::done(2, '2026-12-10T07:00:00Z', null, ['speciality_id' => $eye->id]);
    $read = R::read('consults', AccessFixtures::staff(['APR']), '2026-12-01', '2026-12-31');

    expect(array_column($read['rows'], 'field'))->toBe(['A skin', 'B heart', 'C eye'])
        ->and($read['rows'][1])->toBe(['month' => '2026-12', 'field' => 'B heart', 'done' => 8, 'patient_absent' => 0, 'doctor_absent' => 0, 'cancelled' => 0, 'alert_not_held' => 0, 'wait_average' => 60, 'length_average' => 600])
        // The small one, and the next smallest that would tell it. Nothing says which is which.
        ->and(array_diff_key($read['rows'][0], ['field' => 1]))->toBe(array_diff_key($read['rows'][2], ['field' => 1]))
        ->and($read['rows'][0])->not->toHaveKeys(['done', 'wait_average', 'length_average'])
        ->and($read['sums'])->toBe(['done' => 16, 'patient_absent' => 0, 'doctor_absent' => 0, 'cancelled' => 0, 'alert_not_held' => 0])
        ->and(array_keys(R::report('consults')->narrows(Sight::Sums)))->toBe(['field']);
});

it('asks the database the same number of times for one row and for many', function (): void {
    $count = static function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        R::read('consults', test()->ops, '2027-01-15', '2027-01-15');

        return count(DB::getQueryLog());
    };
    $this->ops = AccessFixtures::staff(['OPS']);
    R::done(1, '2027-01-15T05:00:00Z');
    $count();
    $one = $count();
    R::done(9, '2027-01-15T06:00:00Z');

    expect($count())->toBe($one);
});
