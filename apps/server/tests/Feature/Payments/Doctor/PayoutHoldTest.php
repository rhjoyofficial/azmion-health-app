<?php

declare(strict_types=1);

use App\Core\Time\Clock;
use App\Modules\Doctors\Events\DoctorPhoneChanged;
use App\Modules\Payments\Actions\Approvals\DecideApproval;
use App\Modules\Payments\Actions\Payouts\LiftPayoutHold;
use App\Modules\Payments\Actions\Payouts\StopPayouts;
use App\Modules\Payments\Models\PayoutHold;
use Illuminate\Support\Facades\DB;
use Tests\Support\DoctorMoneyFixtures as Earn;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;

/*
 * The payouts of a doctor stand still (plan-WP-13, `payout_holds`): by the system after number and second step of the login were both changed, or
 * by one person of finance. Only two people let them go on, and neither is the one who changed the login.
 */

beforeEach(function (): void {
    Pay::boot();
    [$this->one, $this->two, $this->three] = [OfficeFixtures::office(['FIN'], 'Finance One'), OfficeFixtures::office(['FIN'], 'Finance Two'), OfficeFixtures::office(['ADM'], 'Admin Three')];
    $this->doctor = Earn::doctor(3000);
    $this->open = fn (): int => PayoutHold::query()->where('doctor_id', $this->doctor)->whereNull('lifted_at')->count();
    $this->ask = fn ($by) => app(LiftPayoutHold::class)->ask($by, $this->doctor, 'I spoke to the doctor on the phone');
});

it('opens after number and second step were both changed, once', function (): void {
    $now = app(Clock::class)->now();
    event(new DoctorPhoneChanged($this->doctor, $now, false));
    expect(($this->open)())->toBe(0);

    event(new DoctorPhoneChanged($this->doctor, $now, true));
    event(new DoctorPhoneChanged($this->doctor, $now, true));

    expect(PayoutHold::query()->sole()->only(['doctor_id', 'reason', 'opened_by']))->toBe(['doctor_id' => $this->doctor, 'reason' => 'recovery_paired', 'opened_by' => null]);
});

it('is lifted by two people', function (): void {
    app(StopPayouts::class)->byHand($this->one, $this->doctor, 'A strange call came in');
    $asked = ($this->ask)($this->one);
    expect(($this->open)())->toBe(1)->and(Pay::problem(fn () => app(DecideApproval::class)->handle($this->one, $asked->id, true))->problem)->toBe('second_person_same');

    app(DecideApproval::class)->handle($this->two, $asked->id, true);

    expect(($this->open)())->toBe(0)->and(PayoutHold::query()->sole()->only(['lifted_by', 'lift_note']))->toBe(['lifted_by' => $this->two->id, 'lift_note' => 'I spoke to the doctor on the phone'])
        ->and(Pay::problem(fn () => ($this->ask)($this->one))->problem)->toBe('nothing_waits');
});

it('stays when the second person says no', function (): void {
    app(StopPayouts::class)->byHand($this->one, $this->doctor, 'A strange call came in');
    app(DecideApproval::class)->handle($this->two, ($this->ask)($this->one)->id, false);

    expect(($this->open)())->toBe(1);
});

it('is not lifted by whoever changed the number or reset the second step', function (string $column): void {
    app(StopPayouts::class)->afterRecovery($this->doctor);
    DB::table('doctors')->where('id', $this->doctor)->update(["{$column}_by" => $this->three->id, "{$column}_at" => '2027-01-15 05:00:00+00']);

    expect(Pay::problem(fn () => ($this->ask)($this->three))->problem)->toBe('hold_own_recovery');
    $asked = ($this->ask)($this->one);
    expect(Pay::problem(fn () => app(DecideApproval::class)->handle($this->three, $asked->id, true))->problem)->toBe('hold_own_recovery')->and(($this->open)())->toBe(1);

    app(DecideApproval::class)->handle($this->two, $asked->id, true);
    expect(($this->open)())->toBe(0);
})->with(['phone_changed', 'second_step_reset']);

it('does not lift a hold that came after the question', function (): void {
    app(StopPayouts::class)->byHand($this->one, $this->doctor, 'A strange call came in');
    $asked = ($this->ask)($this->one);
    app(StopPayouts::class)->afterRecovery($this->doctor);

    expect(Pay::problem(fn () => app(DecideApproval::class)->handle($this->two, $asked->id, true))->problem)->toBe('nothing_waits')->and(($this->open)())->toBe(2);
});

it('lets no doctor stop or free the own payouts from the office', function (): void {
    Pay::samePhone($this->one, Earn::login($this->doctor));
    expect(Pay::problem(fn () => app(StopPayouts::class)->byHand($this->one, $this->doctor, 'A strange call came in'))->problem)->toBe('own_money');

    app(StopPayouts::class)->afterRecovery($this->doctor);
    expect(Pay::problem(fn () => ($this->ask)($this->one))->problem)->toBe('own_money');
});
