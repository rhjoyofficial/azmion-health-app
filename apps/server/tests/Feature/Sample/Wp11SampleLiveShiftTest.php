<?php

declare(strict_types=1);

use App\Core\Ids\SystemActor;
use App\Core\Sample\SampleAction;
use App\Core\Sample\SampleRunner;
use App\Core\Sample\SampleRunStatus;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CalendarFixtures;
use Tests\Support\ReviewPages;

/*
 * sample:reset when a real doctor stands on a published shift whose supervisor is a sample doctor (plan-WP-11, hand-back of
 * 1K-b, point 7). The database refuses a live shift without a supervisor, so the whole reset stopped. The shift is called
 * off instead, as a planner would: the real doctor's seat and duty history stay, and nobody is on duty with no supervisor.
 */

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    Storage::fake('local');
    $this->seed(DatabaseSeeder::class);
    app(SampleRunner::class)->run(SampleAction::Seed);
    // The COMMIT of the seed: its checks run while its rows stand, and the reset is a transaction of its own, as in a real run.
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    $sample = fn (string $code): string => (string) DB::table('doctors')->where('user_id', User::query()->where('email', strtolower($code).'@sample.dorodi.invalid')->value('id'))->value('id');
    $this->boss = $sample('SUP');
    $this->real = CalendarFixtures::doctor();
    DB::table('doctors')->where('id', $this->real)->update(['is_sample' => false, 'bmdc_number' => 'A-778899']);
    /** @param list<string> $supervisors */
    $this->shift = function (string $day, string $supervisor, string $duty): string {
        $id = (string) DB::table('duty_shifts')->insertGetId([
            'kind' => 'instant_gp', 'starts_at' => "{$day} 05:00:00+00", 'ends_at' => "{$day} 09:00:00+00", 'rate_setting_key' => 'shifts.rate.instant_gp_hour_taka',
            'status' => 'planned', 'created_by' => SystemActor::ID,
        ]);
        CalendarFixtures::seat($id, $supervisor, 'supervisor');
        CalendarFixtures::seat($id, $duty);
        CalendarFixtures::publish($id);

        return $id;
    };
});

// A sample seed stores a real picture for every document.
afterEach(fn () => ReviewPages::sweep());

function wp11e1_reset(): void
{
    expect(app(SampleRunner::class)->run(SampleAction::Reset)->status)->toBe(SampleRunStatus::Ok);
    // What the COMMIT of a real run asks.
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
}

it('calls the shift off, keeps the real doctor and the history of the seat, and switches the seat off', function (): void {
    $shift = ($this->shift)('2027-02-01', $this->boss, $this->real);
    DutyShiftMember::query()->where('duty_shift_id', $shift)->where('doctor_id', $this->real)->sole()->transitionTo(DutyAvailability::Available);

    wp11e1_reset();

    $row = DutyShift::query()->findOrFail($shift);
    $seat = $row->members()->sole();
    expect([$row->status, $row->cancelled_by, $row->isLive()])->toBe(['cancelled', SystemActor::ID, false])
        ->and($row->cancel_reason)->not->toBeEmpty()
        ->and([$seat->doctor_id, $seat->availability, $seat->statusEvents()->count()])->toBe([$this->real, 'off', 2])
        ->and(Doctor::query()->whereKey($this->boss)->exists())->toBeFalse();
});

it('leaves a shift alone that keeps a real supervisor, and a draft', function (): void {
    $supervisor = CalendarFixtures::doctor();
    DB::table('doctors')->where('id', $supervisor)->update(['is_sample' => false, 'bmdc_number' => 'A-778900']);
    $kept = ($this->shift)('2027-02-02', $supervisor, $this->real);
    $draft = (string) DB::table('duty_shifts')->insertGetId([
        'kind' => 'instant_gp', 'starts_at' => '2027-02-03 05:00:00+00', 'ends_at' => '2027-02-03 09:00:00+00', 'rate_setting_key' => 'shifts.rate.instant_gp_hour_taka',
        'status' => 'planned', 'created_by' => SystemActor::ID,
    ]);
    CalendarFixtures::seat($draft, $this->boss, 'supervisor');
    CalendarFixtures::seat($draft, $this->real);

    wp11e1_reset();

    expect(DB::table('duty_shifts')->whereIn('id', [$kept, $draft])->pluck('status')->all())->toBe(['planned', 'planned'])
        ->and(DB::table('duty_shift_members')->where('duty_shift_id', $draft)->pluck('doctor_id')->all())->toBe([$this->real]);
});
