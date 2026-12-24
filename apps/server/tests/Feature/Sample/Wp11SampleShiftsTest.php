<?php

declare(strict_types=1);

use App\Core\Sample\SampleAction;
use App\Core\Sample\SampleRunner;
use App\Core\Sample\SampleRunStatus;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ReviewPages;

/*
 * sample:reset after a sample login worked with the roster (plan-WP-11, lead decision R6 point 6). A shift nobody sits in
 * is reached through no doctor, so its maker could not be removed and the whole reset stopped. It goes with its maker; a
 * shift with a real doctor stays, and so does the login that made it: locked and without roles, as R8 does elsewhere.
 */

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    Storage::fake('local');
    $this->seed(DatabaseSeeder::class);
    app(SampleRunner::class)->run(SampleAction::Seed);
    $this->login = fn (string $code): User => User::query()->where('email', strtolower($code).'@sample.dorodi.invalid')->sole();
    /** @param array<string, mixed> $values */
    $this->shift = fn (string $day, array $values = []): string => (string) DB::table('duty_shifts')->insertGetId([
        'kind' => 'instant_gp', 'starts_at' => "{$day} 03:00:00+00", 'ends_at' => "{$day} 07:00:00+00", 'rate_setting_key' => 'shifts.rate.instant_gp_hour_taka',
        'status' => 'planned', 'created_by' => ($this->login)('OPS')->id, ...$values,
    ]);
    // A doctor of the running service: not a sample row, so the reset leaves it alone.
    $this->real = Doctor::factory()->create([
        'user_id' => User::factory()->kind('doctor')->create()->id, 'is_sample' => false, 'bmdc_number' => 'A-778899', 'status' => 'draft', 'is_bookable' => false,
    ]);
});

// A sample seed stores a real picture for every document.
afterEach(fn () => ReviewPages::sweep());

function wp11kb_reset(): void
{
    expect(app(SampleRunner::class)->run(SampleAction::Reset)->status)->toBe(SampleRunStatus::Ok);
}

it('takes a shift nobody sits in away with the sample login that made it', function (): void {
    $ops = ($this->login)('OPS')->id;
    $draft = ($this->shift)('2027-02-01');
    // Published, then cancelled; its one seat was removed and its request closed.
    $cancelled = ($this->shift)('2027-02-02', [
        'status' => 'cancelled', 'published_at' => '2027-01-15 05:00:00+00', 'published_by' => $ops, 'cancelled_at' => '2027-01-15 05:30:00+00', 'cancelled_by' => $ops,
    ]);
    DB::table('duty_shift_swap_requests')->insert([
        'duty_shift_id' => $cancelled, 'requested_by' => ($this->login)('DUT')->id, 'kind' => 'give_up', 'status' => 'closed',
        'decided_by' => $ops, 'decided_at' => '2027-01-15 05:30:00+00', 'decided_reason' => 'shift cancelled',
    ]);

    wp11kb_reset();

    expect(DB::table('duty_shifts')->whereIn('id', [$draft, $cancelled])->count())->toBe(0)
        ->and(User::query()->whereKey($ops)->exists())->toBeFalse();
});

it('leaves a shift with a real doctor, and keeps the login that made it, locked', function (): void {
    $ops = ($this->login)('OPS')->id;
    $shift = ($this->shift)('2027-02-01');
    DB::table('duty_shift_members')->insert([
        ['duty_shift_id' => $shift, 'doctor_id' => $this->real->id, 'role' => 'duty_doctor', 'availability' => 'off'],
        ['duty_shift_id' => $shift, 'doctor_id' => DB::table('doctors')->where('user_id', ($this->login)('DUT')->id)->value('id'), 'role' => 'duty_doctor', 'availability' => 'off'],
    ]);

    wp11kb_reset();

    expect(DB::table('duty_shift_members')->where('duty_shift_id', $shift)->pluck('doctor_id')->all())->toBe([$this->real->id])
        ->and(User::query()->whereKey($ops)->value('status'))->toBe('locked')
        ->and(DB::table('user_roles')->where('user_id', $ops)->whereNull('revoked_at')->count())->toBe(0);

    app(SampleRunner::class)->run(SampleAction::Seed);
    expect(User::query()->whereKey($ops)->value('status'))->toBe('active');
});

it('keeps the sample login that decided about a real doctor or set a fee', function (Closure $write): void {
    $lead = ($this->login)('ML')->id;
    $write($lead, $this->real);

    wp11kb_reset();

    expect(User::query()->whereKey($lead)->value('status'))->toBe('locked')
        ->and(Doctor::query()->whereKey($this->real->id)->exists())->toBeTrue();
})->with([
    'the status of the doctor' => [fn (string $by, Doctor $d) => DB::table('doctor_status_history')->insert(['doctor_id' => $d->id, 'from_status' => 'draft', 'to_status' => 'applied', 'changed_by' => $by, 'changed_at' => '2027-01-15 05:00:00+00'])],
    'the fee of a speciality' => [fn (string $by, Doctor $d) => DB::table('fee_schedules')->insert([
        'speciality_id' => DB::table('specialities')->orderBy('id')->value('id'), 'booking_kind' => 'instant', 'mode' => 'audio', 'fee_taka' => 300,
        'valid_from' => '2027-01-15 05:00:00+00', 'valid_to' => '2027-01-15 05:30:00+00', 'created_by' => $by,
    ])],
]);
