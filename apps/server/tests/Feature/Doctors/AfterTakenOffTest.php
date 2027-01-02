<?php

declare(strict_types=1);

use App\Modules\Doctors\Actions\Review\SetDoctorStatus;
use App\Modules\Doctors\Actions\Roster\AddShiftMember;
use App\Modules\Doctors\Actions\Roster\RemoveShiftMember;
use App\Modules\Doctors\Actions\Roster\SetDutyStatus;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Support\DoctorsOnDuty;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\ReviewFixtures;
use Tests\Support\RosterFixtures;

/*
 * A doctor who was on duty and is taken off a running shift keeps an ended seat, because the duty history is evidence
 * (plan-WP-11 decision 45). That seat holds the doctor no longer: from then on they are free for another shift and for
 * their own patients, and a planner who opens the seat again meets both.
 */

beforeEach(function (): void {
    $this->clock = RosterFixtures::boot();
    $this->ops = AccessFixtures::actor(['OPS']);
    $this->boss = RosterFixtures::doctor(['SUP'], 'Boss');
    $this->duty = RosterFixtures::doctor(['DUT'], 'Duty');
    CalendarFixtures::everyDay($this->duty->id, '16:00', '18:00');
    $this->shift = RosterFixtures::live($this->boss, [$this->duty], '2027-01-17 08:00', '2027-01-17 20:00');
    // Runs already, and goes on after the first one.
    $this->second = RosterFixtures::live(RosterFixtures::doctor(['SUP'], 'Second boss'), [RosterFixtures::doctor(['DUT'], 'Third')], '2027-01-17 09:00', '2027-01-17 21:00');
    DB::transaction(fn (): array => app(ReconcileSlots::class)->handle($this->duty->id));
    $this->add = fn (DutyShift $shift) => app(AddShiftMember::class)->handle($this->ops, $shift, $this->duty->id, MemberRole::DutyDoctor, RosterFixtures::version($shift), 'Plan');
    $this->today = fn (): array => CalendarFixtures::starts($this->duty->id, '2027-01-17');

    // On duty from 09:00.
    $this->clock->set('2027-01-17 03:00:00');
    app(SetDutyStatus::class)->handle(RosterFixtures::login($this->duty), DutyAvailability::Available);
    $this->clock->set('2027-01-17 04:00:00');
});

/** Taken off at 10:00. */
function wp11r4_takeOff(): void
{
    $shift = test()->shift;
    app(RemoveShiftMember::class)->handle(test()->ops, $shift, RosterFixtures::seat($shift, test()->duty), RosterFixtures::version($shift), 'Needed elsewhere');
}

it('is free for another shift at once, also one that runs, and goes on duty there', function (): void {
    expect(RosterFixtures::refused(fn () => ($this->add)($this->second))[0])->toBe('shift_overlap');
    wp11r4_takeOff();
    ($this->add)($this->second);

    app(SetDutyStatus::class)->handle(RosterFixtures::login($this->duty), DutyAvailability::Available);
    expect(array_column(app(DoctorsOnDuty::class)->now(ShiftKind::InstantGp), 'shiftId'))->toBe([$this->second->id])
        ->and(RosterFixtures::seat($this->shift, $this->duty)->checked_out_at)->not->toBeNull();
});

it('has the own free times of the rest of the day again', function (): void {
    expect(($this->today)())->toBe([]);
    wp11r4_takeOff();

    expect(($this->today)())->toBe(['16:00', '16:30', '17:00', '17:30']);
});

it('meets the other shift when a planner opens the seat again', function (): void {
    wp11r4_takeOff();
    ($this->add)($this->second);

    expect(RosterFixtures::refused(fn () => ($this->add)($this->shift))[0])->toBe('shift_overlap');
    // The database says the same when the Action is passed by.
    expect(fn () => DB::transaction(fn () => DB::table('duty_shift_members')->where('duty_shift_id', $this->shift->id)->where('doctor_id', $this->duty->id)->update(['checked_out_at' => null])))
        ->toThrow(QueryException::class, 'is already on duty shift');
});

it('meets the patients who booked meanwhile when a planner opens the seat again, and else gives the times back', function (bool $isBooked): void {
    wp11r4_takeOff();
    if ($isBooked) {
        CalendarFixtures::hold(CalendarFixtures::slotAt($this->duty->id, '2027-01-17 16:30'));
        expect(RosterFixtures::refused(fn () => ($this->add)($this->shift))[0])->toBe('slot_clash')
            ->and(fn () => DB::transaction(fn () => DB::table('duty_shift_members')->where('duty_shift_id', $this->shift->id)->where('doctor_id', $this->duty->id)->update(['checked_out_at' => null])))
            ->toThrow(QueryException::class, 'duty shift overlaps held or booked slot');

        return;
    }
    ($this->add)($this->shift);
    expect(($this->today)())->toBe([])
        ->and(RosterFixtures::seat($this->shift, $this->duty)->checked_out_at)->toBeNull();
})->with(['a patient holds a time' => true, 'nobody booked' => false]);

it('keeps the free times away while the seat is only switched off', function (): void {
    app(SetDutyStatus::class)->handle(RosterFixtures::login($this->duty), DutyAvailability::Off);
    DB::transaction(fn (): array => app(ReconcileSlots::class)->handle($this->duty->id));

    expect(($this->today)())->toBe([])
        ->and(RosterFixtures::refused(fn () => ($this->add)($this->second))[0])->toBe('shift_overlap');
});

it('may leave for good while the shift they were taken off still runs, and the ended seat stays as it is', function (): void {
    $leave = fn () => app(SetDoctorStatus::class)->handle(AccessFixtures::actor(['ML']), $this->duty->id, 'mark_left', 'Moved away', ReviewFixtures::version('doctors', $this->duty->id));
    expect(RosterFixtures::refused($leave)[0])->toBe('on_shift_now');
    wp11r4_takeOff();
    $removed = count(AccessFixtures::audits('duty_member.removed'));
    $leave();

    expect($this->duty->refresh()->status)->toBe('left')
        ->and(RosterFixtures::seat($this->shift, $this->duty)->checked_out_at->toIso8601String())->toBe('2027-01-17T04:00:00+00:00')
        ->and(AccessFixtures::audits('duty_member.removed'))->toHaveCount($removed);
});
