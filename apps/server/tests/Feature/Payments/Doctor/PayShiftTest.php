<?php

declare(strict_types=1);

use App\Modules\Doctors\Actions\Roster\TickShifts;
use App\Modules\Payments\Actions\Earnings\PayShift;
use App\Modules\Payments\Jobs\PayShiftJob;
use App\Modules\Payments\Models\DoctorEarning;
use Illuminate\Support\Facades\DB;
use Tests\Support\DoctorMoneyFixtures as Earn;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RosterFixtures;

/*
 * Duty hours become money (plan-WP-13 decision 51, P16): minutes between coming and going, inside the shift, at the rate the closed shift carries,
 * half up. The shift runs on 17 January from 08:00 to 12:00 in Dhaka, which is 02:00 to 06:00 UTC.
 */

beforeEach(function (): void {
    $this->clock = RosterFixtures::boot();
    Pay::books();
    Pay::set('shifts.rate.instant_gp_hour_taka', 300);
    [$this->boss, $this->duty] = [RosterFixtures::doctor(['SUP']), RosterFixtures::doctor()];
    $this->shift = RosterFixtures::live($this->boss, [$this->duty]);
    $this->worked = function ($doctor, ?string $in, ?string $out): void {
        DB::table('duty_shift_members')->where('duty_shift_id', $this->shift->id)->where('doctor_id', $doctor->id)
            ->update(['checked_in_at' => $in, 'checked_out_at' => $out]);
    };
    $this->close = function (): void {
        $this->clock->set('2027-01-17 06:00:30');
        app()->forgetScopedInstances();
        app(TickShifts::class)->handle();
    };
    $this->row = fn ($doctor): ?DoctorEarning => DoctorEarning::query()->where('doctor_id', $doctor->id)->first();
});

it('pays the minutes of whoever came, as soon as the shift is closed', function (string $in, ?string $out, int $taka): void {
    ($this->worked)($this->duty, $in, $out);
    ($this->close)();
    $row = ($this->row)($this->duty);

    expect($row?->only(['kind', 'duty_shift_id', 'share_taka']))->toBe(['kind' => 'shift', 'duty_shift_id' => $this->shift->id, 'share_taka' => $taka])
        ->and($row?->release_at?->toIso8601ZuluString())->toBe('2027-01-24T06:00:00Z')
        ->and(Earn::books($this->duty->id))->toBe([$taka, 0, 0])
        // Who never came has no row.
        ->and(($this->row)($this->boss))->toBeNull();
})->with([
    'the whole shift' => ['2027-01-17 02:00:00+00', '2027-01-17 06:00:00+00', 1200],
    'came early, went late' => ['2027-01-17 01:40:00+00', '2027-01-17 06:20:00+00', 1200],
    // 131 whole minutes at 5 taka.
    'late and left early' => ['2027-01-17 02:10:00+00', '2027-01-17 04:21:59+00', 655],
    'one minute and a half' => ['2027-01-17 02:00:00+00', '2027-01-17 02:01:30+00', 5],
]);

it('pays to the end of the shift when the doctor forgot to go', function (): void {
    ($this->worked)($this->duty, '2027-01-17 03:00:00+00', null);
    ($this->close)();

    expect(($this->row)($this->duty)?->share_taka)->toBe(900);
});

it('rounds half up', function (): void {
    Pay::set('shifts.rate.instant_gp_hour_taka', 330);
    ($this->worked)($this->duty, '2027-01-17 02:00:00+00', '2027-01-17 02:01:00+00');
    ($this->close)();

    // 5.5 taka.
    expect(($this->row)($this->duty)?->share_taka)->toBe(6);
});

it('writes a row without an entry for nothing, and each row once', function (): void {
    ($this->worked)($this->duty, '2027-01-17 02:00:00+00', '2027-01-17 02:00:40+00');
    ($this->worked)($this->boss, '2027-01-17 02:00:00+00', '2027-01-17 06:00:00+00');
    ($this->close)();
    expect(app(PayShift::class)->handle($this->shift->id))->toBe(0);
    app()->call([new PayShiftJob, 'handle']);

    expect(($this->row)($this->duty)?->only(['share_taka', 'posted_entry_id']))->toBe(['share_taka' => 0, 'posted_entry_id' => null])
        ->and(DoctorEarning::query()->count())->toBe(2)->and(DB::table('journal_entries')->where('kind', 'shift_pay')->count())->toBe(1);
});

it('finds a closed shift in the night whose job was lost', function (): void {
    ($this->worked)($this->duty, '2027-01-17 02:00:00+00', '2027-01-17 06:00:00+00');
    DB::table('duty_shifts')->where('id', $this->shift->id)->update(['status' => 'active']);
    DB::table('duty_shifts')->where('id', $this->shift->id)->update(['status' => 'closed', 'hourly_rate_taka' => 300]);
    $this->clock->set('2027-01-18 01:00:00');
    app()->call([new PayShiftJob, 'handle']);

    expect(($this->row)($this->duty)?->share_taka)->toBe(1200);
});

it('releases the hours after the same days', function (): void {
    ($this->worked)($this->duty, '2027-01-17 02:00:00+00', '2027-01-17 06:00:00+00');
    ($this->close)();
    $this->clock->set('2027-01-24 06:00:00');
    Earn::release();

    expect(Earn::books($this->duty->id))->toBe([0, 1200, 0]);
});
