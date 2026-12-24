<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Doctors\Actions\Roster\AddShiftMember;
use App\Modules\Doctors\Actions\Roster\CopyRosterWeek;
use App\Modules\Doctors\Actions\Roster\DeleteDraftShift;
use App\Modules\Doctors\Actions\Roster\PublishShift;
use App\Modules\Doctors\Actions\Roster\RemoveShiftMember;
use App\Modules\Doctors\Actions\Roster\SaveShift;
use App\Modules\Doctors\Actions\Roster\SetDutyStatus;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Events\ShiftPublished;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use App\Modules\Foundation\Actions\RevokeRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\RosterFixtures;

/*
 * The duty roster (plan-WP-11 decisions 40 to 42, group E1): a shift is drafted, filled and published by operations; the
 * supervisor changes only the duty doctors. Nobody is on a shift and on sale at one time, and nobody sits who may not work.
 */

beforeEach(function (): void {
    $this->clock = RosterFixtures::boot();
    $this->ops = AccessFixtures::actor(['OPS']);
    $this->boss = RosterFixtures::doctor(['SUP'], 'Boss');
    $this->duty = RosterFixtures::doctor(['DUT'], 'Duty');
});

/** Sunday to Saturday 09:00 to 11:00, four times of half an hour a day, on sale. */
function wp11e1_onSale(Doctor $doctor): void
{
    CalendarFixtures::everyDay($doctor->id, '09:00', '11:00');
    DB::transaction(fn () => app(ReconcileSlots::class)->handle($doctor->id));
}

function wp11e1_publish(User $actor, DutyShift $shift, bool $confirm = true): DutyShift
{
    return app(PublishShift::class)->handle($actor, $shift, $confirm, RosterFixtures::version($shift), 'Week is ready');
}

describe('a shift and its times', function (): void {
    it('starts as a draft with the rate setting of its kind', function (ShiftKind $kind): void {
        $speciality = CalendarFixtures::speciality();
        $shift = app(SaveShift::class)->handle($this->ops, null, $kind, $speciality, DhakaTime::fromDhaka('2027-01-17 20:00'), DhakaTime::fromDhaka('2027-01-18 08:00'), null, 'New week');

        expect($shift->status)->toBe('planned')
            ->and($shift->published_at)->toBeNull()
            ->and($shift->rate_setting_key)->toBe($kind->rateSettingKey())
            ->and($shift->speciality_id)->toBe($kind === ShiftKind::Speciality ? $speciality : null)
            ->and($shift->created_by)->toBe($this->ops->id)
            ->and($shift->starts_at->toIso8601String())->toBe('2027-01-17T14:00:00+00:00')
            ->and(AccessFixtures::audits('duty_shift.created'))->toHaveCount(1);
    })->with(ShiftKind::cases());

    it('refuses times that are past, turned round or too long, and a speciality that is off', function (): void {
        $save = fn (string $from, string $to, ShiftKind $kind = ShiftKind::InstantGp, ?string $speciality = null): array => RosterFixtures::refused(
            fn () => app(SaveShift::class)->handle($this->ops, null, $kind, $speciality, DhakaTime::fromDhaka($from), DhakaTime::fromDhaka($to), null, 'New week'));
        $off = CalendarFixtures::speciality();
        DB::table('specialities')->where('id', $off)->update(['is_active' => false]);

        expect($save('2027-01-15 12:00', '2027-01-15 16:00')[0])->toBe('start_in_past')
            ->and($save('2027-01-17 12:00', '2027-01-17 12:00')[0])->toBe('end_before_start')
            ->and($save('2027-01-17 08:00', '2027-01-17 20:01')[0])->toBe('shift_too_long')
            ->and($save('2027-01-17 08:00', '2027-01-17 12:00', ShiftKind::Speciality)[0])->toBe('speciality_needed')
            ->and($save('2027-01-17 08:00', '2027-01-17 12:00', ShiftKind::Speciality, $off)[0])->toBe('speciality_needed')
            ->and(DutyShift::query()->count())->toBe(0);
    });

    it('moves a published shift: the old hours come back on sale, the new ones go, and the doctors are told', function (): void {
        wp11e1_onSale($this->duty);
        $shift = RosterFixtures::draft($this->boss, [$this->duty], '2027-01-17 08:00', '2027-01-17 12:00');
        wp11e1_publish($this->ops, $shift);
        expect(CalendarFixtures::starts($this->duty->id, '2027-01-17'))->toBe([]);

        app(SaveShift::class)->handle($this->ops, $shift->refresh(), ShiftKind::InstantGp, null, DhakaTime::fromDhaka('2027-01-18 08:00'), DhakaTime::fromDhaka('2027-01-18 10:00'), RosterFixtures::version($shift), 'Moved');

        expect(CalendarFixtures::starts($this->duty->id, '2027-01-17'))->toBe(['09:00', '09:30', '10:00', '10:30'])
            ->and(CalendarFixtures::starts($this->duty->id, '2027-01-18'))->toBe(['10:00', '10:30'])
            ->and(RosterFixtures::notices($this->duty, 'doctor.shift_changed'))->toBe(1)
            ->and(RosterFixtures::notices($this->boss, 'doctor.shift_changed'))->toBe(1)
            ->and(AccessFixtures::audits('duty_shift.changed'))->toHaveCount(1);
    });

    it('does not move a published shift onto a time a patient has, nor once it has started, nor from an old page', function (): void {
        wp11e1_onSale($this->duty);
        CalendarFixtures::hold(CalendarFixtures::slotAt($this->duty->id, '2027-01-18 09:00'));
        $shift = RosterFixtures::live($this->boss, [$this->duty], '2027-01-17 14:00', '2027-01-17 18:00');
        $old = RosterFixtures::version($shift);
        $save = fn (string $from, string $to, ?string $version = null) => app(SaveShift::class)->handle($this->ops, $shift->refresh(), ShiftKind::InstantGp, null,
            DhakaTime::fromDhaka($from), DhakaTime::fromDhaka($to), $version ?? RosterFixtures::version($shift), 'Moved');

        [$problem, $status, $facts] = RosterFixtures::refused(fn () => $save('2027-01-18 08:00', '2027-01-18 12:00'));
        expect([$problem, $status])->toBe(['slot_clash', 422])
            ->and($facts['times'])->toBe([['startsAt' => '2027-01-18T09:00:00+06:00', 'endsAt' => '2027-01-18T09:30:00+06:00', 'status' => 'held']]);

        $save('2027-01-17 14:00', '2027-01-17 19:00');
        expect(fn () => $save('2027-01-17 14:00', '2027-01-17 20:00', $old))->toThrow(StaleWrite::class);

        $this->clock->set('2027-01-17 08:00:00'); // 14:00 in Dhaka: it starts now, whatever its status says
        expect(RosterFixtures::refused(fn () => $save('2027-01-17 15:00', '2027-01-17 19:00'))[0])->toBe('shift_started');
    });

    it('deletes a draft with its seats, and never a published shift', function (): void {
        $draft = RosterFixtures::draft($this->boss, [$this->duty]);
        $live = RosterFixtures::live($this->boss, [$this->duty], '2027-01-19 08:00', '2027-01-19 12:00');
        app(DeleteDraftShift::class)->handle($this->ops, $draft, RosterFixtures::version($draft), 'Not needed');

        expect(DutyShift::query()->whereKey($draft->id)->exists())->toBeFalse()
            ->and(RosterFixtures::refused(fn () => app(DeleteDraftShift::class)->handle($this->ops, $live, RosterFixtures::version($live), 'Not needed'))[0])->toBe('already_published')
            ->and(AccessFixtures::audits('duty_shift.deleted'))->toHaveCount(1)
            ->and(RosterFixtures::notices($this->duty, 'doctor.shift_cancelled'))->toBe(0);
    });

    it('asks a reason of staff, and is not there for a supervisor or another role', function (): void {
        $shift = RosterFixtures::live($this->boss, [$this->duty]);
        $boss = RosterFixtures::login($this->boss);
        $save = fn (User $actor, string $reason) => app(SaveShift::class)->handle($actor, $shift, ShiftKind::InstantGp, null,
            DhakaTime::fromDhaka('2027-01-18 08:00'), DhakaTime::fromDhaka('2027-01-18 10:00'), RosterFixtures::version($shift), $reason);

        expect(fn () => $save($this->ops, '  '))->toThrow(ValidationException::class)
            ->and(fn () => $save($boss, 'Mine'))->toThrow(AuthorizationException::class)
            ->and(fn () => $save(FactorsFixtures::user(['FIN'], kind: 'staff'), 'Money'))->toThrow(AuthorizationException::class)
            ->and(fn () => wp11e1_publish($boss, $shift))->toThrow(AuthorizationException::class)
            ->and(fn () => app(CopyRosterWeek::class)->handle($boss, '2027-01-11', '2027-01-18', 'Mine'))->toThrow(AuthorizationException::class);
    });
});

describe('who may sit', function (): void {
    it('names the reason to operations, and tells a supervisor nothing about a colleague', function (Closure $make, string $reason, string $toSupervisor): void {
        $shift = RosterFixtures::live($this->boss, [$this->duty]);
        $doctor = $make();
        $add = fn (User $actor, ?string $why): array => RosterFixtures::refused(
            fn () => app(AddShiftMember::class)->handle($actor, $shift, $doctor->id, MemberRole::DutyDoctor, RosterFixtures::version($shift), $why));

        expect($add($this->ops, 'Ill')[0])->toBe($reason)
            ->and($add($this->ops, 'Ill')[2]['doctorId'])->toBe($doctor->id)
            ->and($add(RosterFixtures::login($this->boss), null))->toBe([$toSupervisor, 422, []])
            ->and(RosterFixtures::seat($shift, $doctor))->toBeNull();
    })->with([
        'no duty role' => [fn () => RosterFixtures::doctor(['SUP']), 'role_missing', 'doctor_not_available'],
        'the duty role was taken' => [function () {
            $doctor = RosterFixtures::doctor(['DUT']);
            app(RevokeRole::class)->handle(RosterFixtures::login($doctor), 'DUT');

            return $doctor;
        }, 'role_missing', 'doctor_not_available'],
        'suspended' => [function () {
            $doctor = RosterFixtures::doctor(['DUT']);
            DB::table('doctors')->where('id', $doctor->id)->update(['status' => 'suspended', 'is_bookable' => false]);

            return $doctor;
        }, 'not_approved', 'doctor_not_available'],
        'the registration ends the day before' => [fn () => RosterFixtures::doctor(['DUT'], validUntil: '2027-01-16'), 'credentials_end', 'doctor_not_available'],
        'on another shift' => [function () {
            $doctor = RosterFixtures::doctor(['DUT']);
            RosterFixtures::draft(null, [$doctor], '2027-01-17 11:59', '2027-01-17 15:00');

            return $doctor;
        }, 'shift_overlap', 'shift_overlap'],
        'a patient holds a time' => [function () {
            $doctor = RosterFixtures::doctor(['DUT']);
            wp11e1_onSale($doctor);
            CalendarFixtures::hold(CalendarFixtures::slotAt($doctor->id, '2027-01-17 10:30'));

            return $doctor;
        }, 'slot_clash', 'slot_clash'],
    ]);

    it('counts the last day of the registration, and a shift that ends at midnight ends on the day before', function (): void {
        $doctor = RosterFixtures::doctor(['DUT'], validUntil: '2027-01-17');
        $untilMidnight = RosterFixtures::draft(null, [], '2027-01-17 18:00', '2027-01-18 00:00');
        $afterMidnight = RosterFixtures::draft(null, [], '2027-01-17 18:00', '2027-01-18 00:01');
        $add = fn (DutyShift $shift) => app(AddShiftMember::class)->handle($this->ops, $shift, $doctor->id, MemberRole::DutyDoctor, RosterFixtures::version($shift), 'Plan');

        expect(RosterFixtures::refused(fn () => $add($afterMidnight))[0])->toBe('credentials_end')
            ->and($add($untilMidnight)->role)->toBe('duty_doctor');
    });

    it('puts a doctor on a published shift: the times inside go, the doctor is told, an older page is stale', function (): void {
        $shift = RosterFixtures::live($this->boss, [$this->duty]);
        $second = RosterFixtures::doctor(['DUT'], 'Second');
        wp11e1_onSale($second);
        $page = RosterFixtures::version($shift);
        app(AddShiftMember::class)->handle(RosterFixtures::login($this->boss), $shift, $second->id, MemberRole::DutyDoctor, $page, null);

        expect(RosterFixtures::seat($shift, $second)?->availability)->toBe('off')
            ->and(CalendarFixtures::starts($second->id, '2027-01-17'))->toBe([])
            ->and(CalendarFixtures::starts($second->id, '2027-01-18'))->toHaveCount(4)
            ->and(RosterFixtures::notices($second, 'doctor.shift_published'))->toBe(1)
            ->and(RosterFixtures::notices($this->duty, 'doctor.shift_changed'))->toBe(0)
            ->and(AccessFixtures::audits('duty_member.added'))->toHaveCount(1);
        expect(fn () => app(RemoveShiftMember::class)->handle($this->ops, $shift, RosterFixtures::seat($shift, $second), $page, 'Old page'))->toThrow(StaleWrite::class);
        expect(RosterFixtures::refused(fn () => app(AddShiftMember::class)->handle($this->ops, $shift, $second->id, MemberRole::DutyDoctor, RosterFixtures::version($shift), 'Again'))[0])->toBe('already_on_shift');
    });

    it('leaves the free times alone while the shift is a draft, and tells nobody', function (): void {
        wp11e1_onSale($this->duty);
        $draft = RosterFixtures::draft($this->boss, []);
        app(AddShiftMember::class)->handle($this->ops, $draft, $this->duty->id, MemberRole::DutyDoctor, RosterFixtures::version($draft), 'Plan');

        expect(CalendarFixtures::starts($this->duty->id, '2027-01-17'))->toHaveCount(4)
            ->and(RosterFixtures::notices($this->duty, 'doctor.shift_published'))->toBe(0);
    });

    it('replaces the supervisor in one step, never takes the last one off, and a supervisor may not touch that seat', function (): void {
        $shift = RosterFixtures::live($this->boss, [$this->duty]);
        $next = RosterFixtures::doctor(['SUP'], 'Next');
        $boss = RosterFixtures::login($this->boss);
        $add = fn (User $actor, ?string $why) => app(AddShiftMember::class)->handle($actor, $shift, $next->id, MemberRole::Supervisor, RosterFixtures::version($shift), $why);

        expect(RosterFixtures::refused(fn () => app(RemoveShiftMember::class)->handle($this->ops, $shift, RosterFixtures::seat($shift, $this->boss), RosterFixtures::version($shift), 'Ill'))[0])->toBe('supervisor_needed')
            ->and(fn () => $add($boss, null))->toThrow(AuthorizationException::class)
            ->and(fn () => app(RemoveShiftMember::class)->handle($boss, $shift, RosterFixtures::seat($shift, $this->boss), RosterFixtures::version($shift), null))->toThrow(AuthorizationException::class);

        $add($this->ops, 'Ill');
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        expect(RosterFixtures::seat($shift, $next)?->role)->toBe('supervisor')
            ->and(RosterFixtures::seat($shift, $this->boss))->toBeNull()
            ->and(RosterFixtures::notices($this->boss, 'doctor.shift_cancelled'))->toBe(1)
            ->and(RosterFixtures::notices($next, 'doctor.shift_published'))->toBe(1);
    });

    it('takes a doctor off: the times come back, the open swap request ends, the doctor is told', function (): void {
        wp11e1_onSale($this->duty);
        $shift = RosterFixtures::draft($this->boss, [$this->duty]);
        wp11e1_publish($this->ops, $shift);
        $seat = RosterFixtures::seat($shift, $this->duty);
        $request = DutyShiftSwapRequest::factory()->create(['duty_shift_member_id' => $seat->id]);
        app(RemoveShiftMember::class)->handle(RosterFixtures::login($this->boss), $shift->refresh(), $seat, RosterFixtures::version($shift), null);

        expect(RosterFixtures::seat($shift, $this->duty))->toBeNull()
            ->and([$request->refresh()->status, $request->decided_reason])->toBe(['closed', 'seat removed'])
            ->and(CalendarFixtures::starts($this->duty->id, '2027-01-17'))->toHaveCount(4)
            ->and(RosterFixtures::notices($this->duty, 'doctor.shift_cancelled'))->toBe(1)
            ->and(AccessFixtures::audits('duty_member.removed'))->toHaveCount(1);
    });

    it('ends the seat of a doctor who was on duty and keeps the history: the switch is gone until a planner adds them again', function (): void {
        $shift = RosterFixtures::live($this->boss, [$this->duty]);
        $user = RosterFixtures::login($this->duty);
        $this->clock->set('2027-01-17 03:00:00');
        app(SetDutyStatus::class)->handle($user, DutyAvailability::Available);
        $this->clock->set('2027-01-17 04:00:00');
        app(RemoveShiftMember::class)->handle($this->ops, $shift, RosterFixtures::seat($shift, $this->duty), RosterFixtures::version($shift), 'Ill');

        $seat = RosterFixtures::seat($shift, $this->duty);
        expect([$seat->role, $seat->availability, $seat->checked_out_at->toIso8601String()])->toBe(['duty_doctor', 'off', '2027-01-17T04:00:00+00:00'])
            ->and(RosterFixtures::refused(fn () => app(SetDutyStatus::class)->handle($user, DutyAvailability::Available))[0])->toBe('not_on_shift')
            ->and(fn () => app(RemoveShiftMember::class)->handle($this->ops, $shift, $seat, RosterFixtures::version($shift), 'Twice'))->toThrow(StaleWrite::class);

        app(AddShiftMember::class)->handle($this->ops, $shift, $this->duty->id, MemberRole::DutyDoctor, RosterFixtures::version($shift), 'Well again');
        expect(app(SetDutyStatus::class)->handle($user, DutyAvailability::Available)->availability)->toBe('available')
            ->and($seat->refresh()->checked_out_at)->toBeNull();
    });

    it('replaces a supervisor who was on duty: that seat ends as a duty doctor seat', function (): void {
        $shift = RosterFixtures::live($this->boss, [$this->duty]);
        $next = RosterFixtures::doctor(['SUP'], 'Next');
        $this->clock->set('2027-01-17 03:00:00');
        app(SetDutyStatus::class)->handle(RosterFixtures::login($this->boss), DutyAvailability::Available);
        app(AddShiftMember::class)->handle($this->ops, $shift, $next->id, MemberRole::Supervisor, RosterFixtures::version($shift), 'Ill');
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        $old = RosterFixtures::seat($shift, $this->boss);
        expect([$old->role, $old->availability])->toBe(['duty_doctor', 'off'])
            ->and($old->checked_out_at)->not->toBeNull()
            ->and(RosterFixtures::seat($shift, $next)->role)->toBe('supervisor');
    });

    it('does not take a doctor off in the middle of a consult, nor change a shift that is over or cancelled', function (): void {
        $shift = RosterFixtures::live($this->boss, [$this->duty]);
        $seat = RosterFixtures::seat($shift, $this->duty);
        DB::table('duty_shift_members')->where('id', $seat->id)->update(['availability' => 'busy']);
        $remove = fn () => app(RemoveShiftMember::class)->handle($this->ops, $shift, $seat, RosterFixtures::version($shift), 'Ill');
        expect(RosterFixtures::refused($remove)[0])->toBe('in_consult');

        $this->clock->set('2027-01-17 06:00:00'); // 12:00 in Dhaka, the end
        expect(RosterFixtures::refused($remove)[0])->toBe('shift_over');

        $cancelled = RosterFixtures::live($this->boss, [], '2027-01-20 08:00', '2027-01-20 12:00');
        DB::table('duty_shifts')->where('id', $cancelled->id)->update(['status' => 'cancelled', 'cancelled_at' => '2027-01-15 06:00:00+00', 'cancelled_by' => $this->ops->id]);
        expect(RosterFixtures::refused(fn () => app(AddShiftMember::class)->handle($this->ops, $cancelled, $this->duty->id, MemberRole::DutyDoctor, RosterFixtures::version($cancelled), 'Late'))[0])->toBe('shift_cancelled');
    });
});

describe('publish', function (): void {
    it('asks first how many free times go, then takes them, tells every doctor and says so after the commit', function (): void {
        Event::fake([ShiftPublished::class]);
        wp11e1_onSale($this->duty);
        $shift = RosterFixtures::draft($this->boss, [$this->duty]);

        [$problem, $status, $facts] = RosterFixtures::refused(fn () => wp11e1_publish($this->ops, $shift, confirm: false));
        expect([$problem, $status, $facts])->toBe(['confirm_free_times', 422, ['freeTimesRemoved' => [['doctorName' => 'Dr. Duty', 'count' => 4]]]])
            ->and($shift->refresh()->published_at)->toBeNull();

        $published = wp11e1_publish($this->ops, $shift);
        expect($published->isLive())->toBeTrue()
            ->and($published->published_by)->toBe($this->ops->id)
            ->and(CalendarFixtures::starts($this->duty->id, '2027-01-17'))->toBe([])
            ->and(RosterFixtures::notices($this->duty, 'doctor.shift_published'))->toBe(1)
            ->and(RosterFixtures::notices($this->boss, 'doctor.shift_published'))->toBe(1)
            ->and(AccessFixtures::audits('duty_shift.published'))->toHaveCount(1);
        Event::assertDispatchedTimes(ShiftPublished::class, 1);
        expect(RosterFixtures::refused(fn () => wp11e1_publish($this->ops, $shift))[0])->toBe('already_published');
    });

    it('is refused without a supervisor, without a duty doctor, after the start, over a patient, or when somebody may no longer sit', function (): void {
        $publish = fn (DutyShift $shift): string => RosterFixtures::refused(fn () => wp11e1_publish($this->ops, $shift))[0];
        expect($publish(RosterFixtures::draft(null, [$this->duty], '2027-01-20 08:00', '2027-01-20 12:00')))->toBe('supervisor_needed')
            ->and($publish(RosterFixtures::draft($this->boss, [], '2027-01-21 08:00', '2027-01-21 12:00')))->toBe('duty_doctor_needed')
            ->and($publish(RosterFixtures::draft($this->boss, [$this->duty], '2027-01-15 11:00', '2027-01-15 14:00')))->toBe('shift_started');

        // The patient came after the doctor got the seat on the draft.
        $other = RosterFixtures::doctor(['DUT']);
        wp11e1_onSale($other);
        $draft = RosterFixtures::draft($this->boss, [$other], '2027-01-22 08:00', '2027-01-22 12:00');
        CalendarFixtures::hold(CalendarFixtures::slotAt($other->id, '2027-01-22 09:30'));
        expect($publish($draft))->toBe('slot_clash');

        // The role went after the seat was given.
        $draft = RosterFixtures::draft($this->boss, [$this->duty], '2027-01-23 08:00', '2027-01-23 12:00');
        app(RevokeRole::class)->handle(RosterFixtures::login($this->duty), 'DUT');
        expect($publish($draft))->toBe('role_missing');
    });
});

describe('copy a week', function (): void {
    it('makes drafts at the same Dhaka hours, leaves out who does not fit with the reason, and adds nothing the second time', function (): void {
        $ending = RosterFixtures::doctor(['DUT'], 'Ending', '2027-01-20');
        $gone = RosterFixtures::doctor(['DUT'], 'Gone');
        RosterFixtures::live($this->boss, [$this->duty, $ending, $gone], '2027-01-17 20:00', '2027-01-18 08:00');
        $cancelled = RosterFixtures::live($this->boss, [], '2027-01-16 08:00', '2027-01-16 12:00');
        DB::table('duty_shifts')->where('id', $cancelled->id)->update(['status' => 'cancelled', 'cancelled_at' => '2027-01-15 06:00:00+00', 'cancelled_by' => $this->ops->id]);
        DB::table('doctors')->where('id', $gone->id)->update(['status' => 'suspended', 'is_bookable' => false]);

        $copy = fn (string $to = '2027-01-18'): array => app(CopyRosterWeek::class)->handle($this->ops, '2027-01-11', $to, 'Same as last week');
        $answer = $copy();
        $new = DutyShift::query()->where('starts_at', '2027-01-24 14:00:00+00')->sole();

        expect($answer['made'])->toBe(1)
            ->and($answer['leftOut'])->toEqualCanonicalizing([
                ['doctorName' => 'Dr. Ending', 'startsAt' => '2027-01-24T20:00:00+06:00', 'reason' => 'credentials_end'],
                ['doctorName' => 'Dr. Gone', 'startsAt' => '2027-01-24T20:00:00+06:00', 'reason' => 'not_approved'],
            ])
            ->and([$new->status, $new->published_at])->toBe(['planned', null])
            ->and($new->ends_at->toIso8601String())->toBe('2027-01-25T02:00:00+00:00')
            ->and($new->members()->orderBy('role')->pluck('role', 'doctor_id')->all())->toEqual([$this->duty->id => 'duty_doctor', $this->boss->id => 'supervisor'])
            ->and($copy())->toBe(['made' => 0, 'leftOut' => []])
            ->and(RosterFixtures::notices($this->duty, 'doctor.shift_published'))->toBe(0);
    });

    it('goes from a Monday to a coming Monday only', function (): void {
        $copy = fn (string $from, string $to): string => RosterFixtures::refused(fn () => app(CopyRosterWeek::class)->handle($this->ops, $from, $to, 'Plan'))[0];

        expect($copy('2027-01-12', '2027-01-18'))->toBe('not_a_monday')
            ->and($copy('2027-01-11', '2027-01-19'))->toBe('not_a_monday')
            ->and($copy('2027-01-04', '2027-01-11'))->toBe('week_not_ahead')
            ->and($copy('2027-01-18', '2027-01-18'))->toBe('week_not_ahead');
    });
});
