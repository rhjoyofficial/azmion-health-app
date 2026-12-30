<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Payments\Actions\Approvals\DecideApproval;
use App\Modules\Payments\Actions\Earnings\LeftShare;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\LeftShares;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DoctorMoneyFixtures as Earn;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;

/*
 * The doctor did not come and the rule gave back less than all (`refunds.doctor_no_show_bp`): what is left was earned by nobody. It is never
 * released by itself; two people say whether the patient or the doctor gets it (plan-WP-13 decision 37, departure of 29 Dec 2026).
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->user, $this->person] = BookingFixtures::patient();
    $this->doctor = CalendarFixtures::doctor();
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-17 09:00'));
    Pay::paid($this->user, $this->booking->id);
    [$this->ann, $this->ben] = [OfficeFixtures::office(['FIN'], 'Ann Finance'), OfficeFixtures::office(['ADM'], 'Ben Admin')];
    // Half goes back into the wallet: 200 of the 400 of the doctor are left.
    DB::table('bookings')->where('id', $this->booking->id)->update(['status' => 'no_show_doctor', 'refund_bp' => 5000, 'refund_reason' => 'doctor_no_show', 'refund_decided_at' => '2027-01-17 04:00:00+00', 'refund_to' => 'wallet']);
    $this->clock->set('2027-01-17 05:00:00');
    $this->list = fn (): array => array_map(static fn (DoctorEarning $one): int => $one->share_taka - $one->clawed_back_taka, app(LeftShares::class)->first(10));
    $this->settled = function (): DoctorEarning {
        app(SettleBookingDebts::class)->handle($this->booking->id);
        Earn::release();

        return DoctorEarning::query()->where('booking_id', $this->booking->id)->sole();
    };
    $this->ask = function (string $way): string {
        $earning = ($this->settled)();
        app()->forgetScopedInstances();

        return app(LeftShare::class)->ask($this->ann, $earning->id, $way, 'We spoke to both of them')->id;
    };
    $this->answer = function (string $id, bool $agrees = true): void {
        app()->forgetScopedInstances();
        app(DecideApproval::class)->handle($this->ben, $id, $agrees);
        Pay::commitChecks();
    };
});

it('waits for people, and only once the refund of the rule is through', function (): void {
    Earn::release();
    expect(($this->list)())->toBe([]);

    ($this->settled)();
    expect(($this->list)())->toBe([200]);

    $this->clock->set('2027-06-01 05:00:00');
    Earn::release();
    expect(($this->list)())->toBe([200])->and(Earn::books($this->doctor))->toBe([200, 0, 0]);
});

it('is not in the list when all of it went back', function (): void {
    DB::table('bookings')->where('id', $this->booking->id)->update(['refund_bp' => 10000]);
    ($this->settled)();

    expect(($this->list)())->toBe([])->and(Earn::books($this->doctor))->toBe([0, 0, 0]);
});

it('goes to the patient when two people say so', function (): void {
    $id = ($this->ask)(LeftShare::TO_PATIENT);
    expect(Earn::books($this->doctor))->toBe([200, 0, 0])->and(($this->list)())->toBe([200]);

    ($this->answer)($id);

    $refund = Refund::query()->where('cause_ref', $id)->sole();
    expect($refund->only(['amount_taka', 'doctor_clawback_taka', 'platform_part_taka', 'reason_code', 'requested_by', 'approved_by']))
        ->toBe(['amount_taka' => 200, 'doctor_clawback_taka' => 200, 'platform_part_taka' => 0, 'reason_code' => 'doctor_no_show', 'requested_by' => $this->ann->id, 'approved_by' => $this->ben->id])
        ->and(Earn::books($this->doctor))->toBe([0, 0, 0])->and(($this->list)())->toBe([]);
});

it('goes to the doctor when two people say so', function (): void {
    ($this->answer)(($this->ask)(LeftShare::TO_DOCTOR));

    expect(Earn::books($this->doctor))->toBe([0, 200, 0])->and(($this->list)())->toBe([])->and(Refund::query()->where('reason_code', 'doctor_no_show')->count())->toBe(1);
});

it('stays when the second person says no, and can be asked again', function (): void {
    $id = ($this->ask)(LeftShare::TO_DOCTOR);
    ($this->answer)($id, false);

    expect(Earn::books($this->doctor))->toBe([200, 0, 0])->and(($this->list)())->toBe([200])
        ->and(($this->ask)(LeftShare::TO_PATIENT))->not->toBe($id);
});

it('needs somebody else for the yes, and nobody from either side', function (): void {
    $id = ($this->ask)(LeftShare::TO_DOCTOR);
    expect(Pay::problem(fn () => app(DecideApproval::class)->handle($this->ann, $id, true))->problem)->toBe('second_person_same');

    // It goes to the doctor, and the patient's side may not decide it either: they have a word in both answers.
    $this->user->forceFill(User::factory()->withPhone()->make()->only(['phone_enc', 'phone_hash']))->save();
    foreach ([$this->user, Earn::login($this->doctor)] as $side) {
        Pay::samePhone($this->ben, $side);
        app()->forgetScopedInstances();
        expect(Pay::problem(fn () => app(DecideApproval::class)->handle($this->ben, $id, true))->problem)->toBe('own_money');
    }

    DB::table('money_approvals')->where('id', $id)->update(['status' => 'expired', 'decided_at' => now()]);
    // One login of a kind has the number: it goes from the one to the other.
    $this->ben->forceFill(User::factory()->withPhone()->make()->only(['phone_enc', 'phone_hash']))->save();
    Pay::samePhone($this->ann, Earn::login($this->doctor));
    expect(Pay::problem(fn () => ($this->ask)(LeftShare::TO_PATIENT))->problem)->toBe('own_money');
});

it('asks for what is there now, not for what was there then', function (): void {
    $id = ($this->ask)(LeftShare::TO_DOCTOR);
    DB::table('doctor_earnings')->where('booking_id', $this->booking->id)->update(['clawed_back_taka' => 250]);

    expect(Pay::problem(fn () => ($this->answer)($id))->problem)->toBe('nothing_waits');
});

it('is only for a share that nobody earned', function (): void {
    $earning = ($this->settled)();
    DB::table('bookings')->where('id', $this->booking->id)->update(['status' => 'no_show_patient']);

    expect(Pay::problem(fn () => app(LeftShare::class)->ask($this->ann, $earning->id, LeftShare::TO_DOCTOR, 'We spoke to both of them'))->problem)->toBe('nothing_waits');
});
