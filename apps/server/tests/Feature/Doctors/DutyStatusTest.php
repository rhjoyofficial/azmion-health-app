<?php

declare(strict_types=1);

use App\Modules\Doctors\Actions\Roster\SetDutyStatus;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Events\DutyStatusChanged;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorConsentRecord;
use App\Modules\Doctors\Models\DutyStatusEvent;
use App\Modules\Doctors\Support\DoctorsOnDuty;
use App\Modules\Doctors\Support\DutyAvailabilityPort;
use App\Modules\Foundation\Actions\RevokeRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\RosterFixtures;

/*
 * Who is on duty now (plan-WP-11 decisions 43 and 44). In an emergency the app calls whoever this names, so every way a
 * doctor can stop being the right one is asked here: not on shift, off, on a break, with a patient, taken off the shift,
 * suspended, left, an ended registration, no role, a locked login.
 */

beforeEach(function (): void {
    $this->clock = RosterFixtures::boot();
    $this->boss = RosterFixtures::doctor(['SUP'], 'Boss');
    $this->duty = RosterFixtures::doctor(['DUT'], 'Duty');
    $this->shift = RosterFixtures::live($this->boss, [$this->duty]); // Sunday 08:00 to 12:00 in Dhaka
    $this->running = fn () => $this->clock->set('2027-01-17 03:00:00');
    $this->set = fn (DutyAvailability $to, ?Doctor $doctor = null) => app(SetDutyStatus::class)->handle(RosterFixtures::login($doctor ?? $this->duty), $to);
    $this->refused = fn (DutyAvailability $to, ?Doctor $doctor = null): string => RosterFixtures::refused(fn () => ($this->set)($to, $doctor))[0];
});

/** What the instant queue is given. @return list<string> */
function wp11e1_onDuty(ShiftKind $kind = ShiftKind::InstantGp, ?string $speciality = null): array
{
    return array_column(app(DoctorsOnDuty::class)->now($kind, $speciality), 'doctorId');
}

describe('the switch of the doctor', function (): void {
    it('goes on duty, on a break, back and off, with the history, the first check-in and one event each', function (): void {
        Event::fake([DutyStatusChanged::class]);
        ($this->running)();
        $seat = ($this->set)(DutyAvailability::Available);
        expect($seat->checked_in_at->toIso8601String())->toBe('2027-01-17T03:00:00+00:00');
        $this->clock->set('2027-01-17 04:00:00');
        ($this->set)(DutyAvailability::Away);
        ($this->set)(DutyAvailability::Available);
        ($this->set)(DutyAvailability::Available); // the same again: nothing happens
        ($this->set)(DutyAvailability::Off);

        $seat->refresh();
        expect($seat->checked_in_at->toIso8601String())->toBe('2027-01-17T03:00:00+00:00')
            ->and($seat->checked_out_at)->toBeNull()
            ->and(DutyStatusEvent::query()->where('duty_shift_member_id', $seat->id)->orderBy('changed_at')->orderBy('id')->get()->map(fn ($e) => "{$e->from_status}>{$e->to_status}")->all())
            ->toBe(['off>available', 'available>away', 'away>available', 'available>off'])
            ->and(AccessFixtures::audits('duty_status.changed'))->toHaveCount(4);
        Event::assertDispatchedTimes(DutyStatusChanged::class, 4);
    });

    it('works only on an own published shift, from its first minute to its last, by the clock', function (): void {
        expect(($this->refused)(DutyAvailability::Available))->toBe('not_on_shift');
        $this->clock->set('2027-01-17 01:59:59');
        expect(($this->refused)(DutyAvailability::Available))->toBe('not_on_shift');
        $this->clock->set('2027-01-17 02:00:00');
        expect(($this->set)(DutyAvailability::Available)->availability)->toBe('available');
        $this->clock->set('2027-01-17 06:00:00');
        expect(($this->refused)(DutyAvailability::Off))->toBe('not_on_shift')
            ->and(($this->refused)(DutyAvailability::Available, RosterFixtures::doctor(['DUT'])))->toBe('not_on_shift');
    });

    it('does not count a draft or a cancelled shift', function (): void {
        $other = RosterFixtures::doctor(['DUT']);
        $draft = RosterFixtures::draft(null, [$other]);
        ($this->running)();
        expect(($this->refused)(DutyAvailability::Available, $other))->toBe('not_on_shift');
        DB::table('duty_shifts')->where('id', $this->shift->id)->update(['status' => 'cancelled', 'cancelled_at' => '2027-01-15 06:00:00+00', 'cancelled_by' => $this->duty->user_id]);
        expect(($this->refused)(DutyAvailability::Available))->toBe('not_on_shift')->and($draft->refresh()->status)->toBe('planned');
    });

    it('is refused to who may not work, and going off is refused to nobody', function (Closure $change, string $problem): void {
        ($this->running)();
        ($this->set)(DutyAvailability::Available);
        ($this->set)(DutyAvailability::Away);
        $change($this->duty);

        expect(($this->refused)(DutyAvailability::Available))->toBe($problem)
            ->and(($this->set)(DutyAvailability::Off)->availability)->toBe('off');
    })->with([
        'suspended' => [fn (Doctor $d) => DB::table('doctors')->where('id', $d->id)->update(['status' => 'suspended', 'is_bookable' => false]), 'duty_not_allowed'],
        'the registration ended yesterday' => [fn (Doctor $d) => DB::table('doctor_credentials')->where('doctor_id', $d->id)->update(['expires_on' => '2027-01-16']), 'duty_not_allowed'],
        'the agreement was taken back' => [fn (Doctor $d) => DoctorConsentRecord::factory()->create(['doctor_id' => $d->id, 'action' => 'withdrawn', 'recorded_at' => '2027-01-17 02:30:00+00']), 'doctor_consent_required'],
    ]);

    it('needs the role of the seat, also when the login keeps the other duty role', function (): void {
        $both = RosterFixtures::doctor(['DUT', 'SUP']);
        RosterFixtures::live(RosterFixtures::doctor(['SUP']), [$both], '2027-01-18 08:00', '2027-01-18 12:00');
        app(RevokeRole::class)->handle(RosterFixtures::login($both), 'DUT');
        $this->clock->set('2027-01-18 03:00:00');

        expect(($this->refused)(DutyAvailability::Available, $both))->toBe('duty_not_allowed');
    });

    it('lets a hidden doctor work: hidden means the patient list only (owner, 19 Dec 2026)', function (): void {
        DB::table('doctors')->where('id', $this->duty->id)->update(['is_hidden' => true, 'is_bookable' => false]);
        ($this->running)();
        ($this->set)(DutyAvailability::Available);

        expect(wp11e1_onDuty())->toBe([$this->duty->id]);
    });

    it('is not moved by the doctor during a consult, takes a break only from duty, and never sets busy', function (): void {
        ($this->running)();
        expect(($this->refused)(DutyAvailability::Away))->toBe('not_on_duty');
        $seat = ($this->set)(DutyAvailability::Available);
        app(DutyAvailabilityPort::class)->markBusy($seat->id);

        expect(($this->refused)(DutyAvailability::Off))->toBe('in_consult')
            ->and(($this->refused)(DutyAvailability::Available))->toBe('in_consult')
            ->and(fn () => ($this->set)(DutyAvailability::Busy))->toThrow(InvalidArgumentException::class)
            ->and(fn () => app(SetDutyStatus::class)->handle(FactorsFixtures::user(['OPS'], kind: 'staff'), DutyAvailability::Off))->toThrow(AuthorizationException::class);
    });
});

describe('who is on duty now', function (): void {
    it('names only a duty doctor who switched on, on a running shift of that kind', function (): void {
        $off = RosterFixtures::doctor(['DUT'], 'Off');
        CalendarFixtures::seat($this->shift->id, $off->id);
        ($this->running)();
        expect(wp11e1_onDuty())->toBe([]);
        ($this->set)(DutyAvailability::Available);
        ($this->set)(DutyAvailability::Available, $this->boss); // a supervisor is on duty too, but takes no patient of the queue

        expect(wp11e1_onDuty())->toBe([$this->duty->id])
            ->and(wp11e1_onDuty(ShiftKind::ChatReview))->toBe([]);
        ($this->set)(DutyAvailability::Away);
        expect(wp11e1_onDuty())->toBe([]);
    });

    it('asks for the speciality and never gives a doctor of another one', function (): void {
        $doctor = RosterFixtures::doctor(['DUT'], 'Skin');
        $skin = CalendarFixtures::primary($doctor->id);
        RosterFixtures::live(RosterFixtures::doctor(['SUP']), [$doctor], values: ['kind' => 'speciality', 'speciality_id' => $skin, 'rate_setting_key' => 'shifts.rate.speciality_hour_taka']);
        ($this->running)();
        ($this->set)(DutyAvailability::Available, $doctor);

        expect(wp11e1_onDuty(ShiftKind::Speciality, $skin))->toBe([$doctor->id])
            ->and(wp11e1_onDuty(ShiftKind::Speciality, CalendarFixtures::speciality()))->toBe([])
            ->and(wp11e1_onDuty(ShiftKind::Speciality))->toBe([]);
    });

    it('drops a doctor at once when the seat still says available', function (Closure $change): void {
        ($this->running)();
        ($this->set)(DutyAvailability::Available);
        expect(wp11e1_onDuty())->toBe([$this->duty->id]);
        $change($this->duty, $this->shift->id);

        // Only the change itself: nobody switched the seat off.
        expect(RosterFixtures::seat($this->shift, $this->duty)->availability)->toBe('available')
            ->and(wp11e1_onDuty())->toBe([]);
    })->with([
        'suspended' => [fn (Doctor $d) => DB::table('doctors')->where('id', $d->id)->update(['status' => 'suspended', 'is_bookable' => false])],
        'the registration ended' => [fn (Doctor $d) => DB::table('doctor_credentials')->where('doctor_id', $d->id)->update(['expires_on' => '2027-01-16'])],
        'the role was taken' => [fn (Doctor $d) => app(RevokeRole::class)->handle(RosterFixtures::login($d), 'DUT')],
        'the login is locked' => [fn (Doctor $d) => DB::table('users')->where('id', $d->user_id)->update(['status' => 'locked'])],
        'the seat was ended' => [fn (Doctor $d) => DB::table('duty_shift_members')->where('doctor_id', $d->id)->update(['checked_out_at' => '2027-01-17 03:00:00+00'])],
        'the shift was closed' => [fn (Doctor $d, string $shift) => DB::table('duty_shifts')->where('id', $shift)->update(['status' => 'closed', 'hourly_rate_taka' => 400])],
    ]);

    it('puts who waited longest first, and who never had an offer before all', function (): void {
        [$second, $third] = [RosterFixtures::doctor(['DUT'], 'Second'), RosterFixtures::doctor(['DUT'], 'Third')];
        foreach ([$second, $third] as $doctor) {
            CalendarFixtures::seat($this->shift->id, $doctor->id);
        }
        ($this->running)();
        foreach ([$this->duty, $second, $third] as $doctor) {
            ($this->set)(DutyAvailability::Available, $doctor);
        }
        $last = fn (Doctor $doctor, string $at) => DB::table('duty_shift_members')->where('doctor_id', $doctor->id)->update(['last_assigned_at' => $at]);
        $last($this->duty, '2027-01-17 02:50:00+00');
        $last($second, '2027-01-17 02:40:00+00');

        expect(wp11e1_onDuty())->toBe([$third->id, $second->id, $this->duty->id]);
    });
});

describe('the port of the queue and the call', function (): void {
    it('moves a seat only from the state the queue left it in', function (): void {
        ($this->running)();
        $port = app(DutyAvailabilityPort::class);
        $id = RosterFixtures::seat($this->shift, $this->duty)->id;
        expect($port->markBusy($id))->toBeFalse(); // off
        ($this->set)(DutyAvailability::Available);
        expect([$port->markFree($id), $port->markBusy($id), $port->markBusy($id)])->toBe([false, true, false])
            ->and(wp11e1_onDuty())->toBe([])
            ->and($port->markFree($id))->toBeTrue()
            ->and(wp11e1_onDuty())->toBe([$this->duty->id])
            ->and($port->markAway($id, 'offer not answered'))->toBeTrue()
            ->and($port->markAway($id, 'offer not answered'))->toBeFalse()
            ->and($port->markBusy('0199aaaa-0000-7000-8000-000000000000'))->toBeFalse();
    });

    it('never brings back a doctor who was switched off during the consult', function (): void {
        ($this->running)();
        $seat = ($this->set)(DutyAvailability::Available);
        app(DutyAvailabilityPort::class)->markBusy($seat->id);
        $seat->refresh()->transitionTo(DutyAvailability::Off, 'suspended');

        expect(app(DutyAvailabilityPort::class)->markFree($seat->id))->toBeFalse()
            ->and($seat->refresh()->availability)->toBe('off');
    });
});
