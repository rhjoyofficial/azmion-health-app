<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Doctors\Actions\Application\SubmitApplication;
use App\Modules\Doctors\Actions\Review\EraseDoctorApplication;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\ErasureDay;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\RacePair;

/*
 * The night job against whoever touches the same application in that moment (plan-WP-11 races 29 and 37): it is erased, or it
 * is not, never half of each. Two connections that commit, in an order fixed without a clock (RacePair).
 *
 * The guard is the second look at the row under its lock. Without it the "sent again" and "day moved" cases erase what was
 * just saved (runs-W11-3b.sh, "naive").
 */

beforeEach(function (): void {
    TestClock::install('2027-01-15 21:50:00'); // 03:50 on 16 January in Dhaka
    $this->pair = new RacePair;
    $this->make = fn (string $status, string $since): Doctor => $this->pair->committed(function () use ($status, $since): Doctor {
        $doctor = Doctor::factory()->create(['user_id' => User::factory()->kind('doctor')->sample()->create()->id, 'status' => $status, 'is_bookable' => false]);
        if ($status === 'rejected') {
            DB::table('doctor_status_history')->insert(['doctor_id' => $doctor->id, 'from_status' => 'applied', 'to_status' => 'rejected', 'changed_at' => $since]);
        }
        DB::table('doctors')->where('id', $doctor->id)->update(['updated_at' => $since]);

        return $doctor->refresh();
    });
    // What the night job does with one application.
    $this->night = fn (Doctor $doctor): Closure => fn (): string => app(EraseDoctorApplication::class)
        ->handle($doctor->id, fn (Doctor $now) => app(ErasureDay::class)->run($now, (string) Str::uuid7()))->value;
    $this->row = fn (Doctor $doctor): object => $this->pair->on(fn (): object => DB::table('doctors')->where('id', $doctor->id)->first(['status', 'full_name', 'erased_at']));
});

afterEach(function (): void {
    $this->pair->down();
});

it('does not erase an application whose day was moved a moment before', function (string $level): void {
    $doctor = ($this->make)('rejected', '2026-01-01 00:00:00+00');

    $answer = $this->pair->raceThenAgain($level,
        fn () => DB::table('doctors')->where('id', $doctor->id)
            ->update(['erase_after' => '2027-06-01 18:00:00+00', 'retention_override_by' => $doctor->user_id, 'retention_override_reason' => 'asked for time']),
        ($this->night)($doctor));

    expect($answer)->toBe(['waited' => true, 'value' => 'not_due', 'error' => null])
        ->and(($this->row)($doctor)->erased_at)->toBeNull();
})->with(RacePair::LEVELS);

it('does not erase an application that was sent again a moment before', function (string $level, string $status): void {
    $doctor = ($this->make)($status, '2026-01-01 00:00:00+00');

    $answer = $this->pair->raceThenAgain($level,
        fn () => Doctor::query()->findOrFail($doctor->id)->fill(['submitted_at' => '2027-01-15 21:50:00+00'])->transitionTo(DoctorStatus::Applied),
        ($this->night)($doctor));

    expect($answer)->toBe(['waited' => true, 'value' => 'not_due', 'error' => null])
        ->and([($this->row)($doctor)->status, ($this->row)($doctor)->erased_at, ($this->row)($doctor)->full_name])->toBe(['applied', null, $doctor->full_name]);
})->with(RacePair::LEVELS)->with(['rejected', 'draft']);

it('does not erase a draft that was saved a moment before', function (string $level): void {
    $doctor = ($this->make)('draft', '2026-01-01 00:00:00+00');

    $answer = $this->pair->raceThenAgain($level, fn () => ETag::touch('doctors', $doctor->id), ($this->night)($doctor));

    expect($answer)->toBe(['waited' => true, 'value' => 'not_due', 'error' => null])
        ->and(($this->row)($doctor)->erased_at)->toBeNull();
})->with(RacePair::LEVELS);

it('takes no application that was erased a moment before', function (): void {
    $doctor = ($this->make)('draft', '2026-01-01 00:00:00+00');
    $login = $doctor->user;

    $answer = $this->pair->race('READ COMMITTED', ($this->night)($doctor), fn () => app(SubmitApplication::class)->handle($login, 1));

    expect($answer['waited'])->toBeTrue()
        ->and($answer['error'])->toStartWith('Illuminate\Database\Eloquent\ModelNotFoundException')
        ->and([($this->row)($doctor)->status, ($this->row)($doctor)->full_name])->toBe(['draft', 'Erased applicant']);
});

it('erases once when two runs meet', function (string $level): void {
    $doctor = ($this->make)('rejected', '2026-01-01 00:00:00+00');

    $answer = $this->pair->raceThenAgain($level, ($this->night)($doctor), ($this->night)($doctor));

    expect($answer)->toBe(['waited' => true, 'value' => 'not_due', 'error' => null])
        ->and($this->pair->on(fn (): int => DB::table('deletion_logs')->where('data_type', 'doctors')->where('record_id', $doctor->id)->count()))->toBe(1);
})->with(RacePair::LEVELS);
