<?php

declare(strict_types=1);

use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Doctors\Actions\Roster\AddShiftMember;
use App\Modules\Doctors\Actions\Roster\CopyRosterWeek;
use App\Modules\Doctors\Actions\Roster\PublishShift;
use App\Modules\Doctors\Actions\Roster\RemoveShiftMember;
use App\Modules\Doctors\Actions\Roster\SaveShift;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Support\DoctorsOnDuty;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\RosterFixtures;

/*
 * Two rules of the lead on top of plan-WP-11 decision 42. A duty doctor on a shift of a speciality holds that speciality,
 * because the queue sends its patients to whoever sits there; the supervisor need not. And the last duty doctor of a
 * published shift can always be taken off, because somebody who is ill must be able to go.
 */

beforeEach(function (): void {
    $this->clock = RosterFixtures::boot();
    $this->ops = AccessFixtures::actor(['OPS']);
    $this->boss = RosterFixtures::doctor(['SUP'], 'Boss');
    $this->skin = CalendarFixtures::speciality();
    // The speciality of the shift is the second one of this doctor: any that is held will do, not only the first.
    $this->expert = RosterFixtures::doctor(['DUT'], 'Expert');
    wp11e1q_give($this->expert, $this->skin);
    $this->other = RosterFixtures::doctor(['DUT'], 'Other');
});

function wp11e1q_give(Doctor $doctor, string $speciality): void
{
    DB::table('doctor_specialities')->insert(['doctor_id' => $doctor->id, 'speciality_id' => $speciality, 'is_primary' => false]);
}

/** @return array<string, string> the values of a shift of this speciality */
function wp11e1q_of(string $speciality): array
{
    return ['kind' => 'speciality', 'speciality_id' => $speciality, 'rate_setting_key' => ShiftKind::Speciality->rateSettingKey()];
}

function wp11e1q_add(User $actor, DutyShift $shift, Doctor $doctor, MemberRole $role = MemberRole::DutyDoctor): void
{
    app(AddShiftMember::class)->handle($actor, $shift, $doctor->id, $role, RosterFixtures::version($shift), 'Plan');
}

function wp11e1q_save(DutyShift $shift, ShiftKind $kind, ?string $speciality): DutyShift
{
    return app(SaveShift::class)->handle(test()->ops, $shift->refresh(), $kind, $speciality,
        DhakaTime::toDhaka($shift->starts_at), DhakaTime::toDhaka($shift->ends_at), RosterFixtures::version($shift), 'Other work');
}

describe('a duty doctor on a shift of a speciality', function (): void {
    it('must hold it, as the first or as another one', function (): void {
        $shift = RosterFixtures::draft($this->boss, [], values: wp11e1q_of($this->skin));
        [$problem, $status, $facts] = RosterFixtures::refused(fn () => wp11e1q_add($this->ops, $shift, $this->other));

        expect([$problem, $status])->toBe(['speciality_missing', 422])
            ->and($facts)->toBe(['doctorId' => $this->other->id, 'times' => []])
            ->and(RosterFixtures::seat($shift, $this->other))->toBeNull();
        wp11e1q_add($this->ops, $shift, $this->expert);
        expect(RosterFixtures::seat($shift, $this->expert)->role)->toBe('duty_doctor');
    });

    it('is not asked for on a shift of another kind, nor of the supervisor', function (): void {
        wp11e1q_add($this->ops, $gp = RosterFixtures::draft(null, []), $this->other);
        wp11e1q_add($this->ops, $skin = RosterFixtures::draft(null, [], '2027-01-18 08:00', '2027-01-18 12:00', wp11e1q_of($this->skin)), $this->boss, MemberRole::Supervisor);

        expect(RosterFixtures::seat($gp, $this->other))->not->toBeNull()
            ->and(RosterFixtures::seat($skin, $this->boss)->role)->toBe('supervisor');
    });

    it('tells a supervisor only that this doctor cannot be chosen', function (): void {
        $shift = RosterFixtures::live($this->boss, [$this->expert], values: wp11e1q_of($this->skin));

        expect(RosterFixtures::refused(fn () => wp11e1q_add(RosterFixtures::login($this->boss), $shift, $this->other)))
            ->toBe(['doctor_not_available', 422, []]);
    });

    it('is asked again when the shift is published', function (): void {
        $shift = RosterFixtures::draft($this->boss, [$this->expert, $this->other], values: wp11e1q_of($this->skin));
        $publish = fn () => app(PublishShift::class)->handle($this->ops, $shift->refresh(), true, RosterFixtures::version($shift), 'Ready');

        [$problem, , $facts] = RosterFixtures::refused($publish);
        expect([$problem, $facts['doctorId']])->toBe(['speciality_missing', $this->other->id]);
        wp11e1q_give($this->other, $this->skin);
        expect($publish()->isLive())->toBeTrue();
    });

    it('is asked when the kind or the speciality of a shift with seats changes', function (): void {
        $shift = RosterFixtures::draft($this->boss, [$this->expert]);
        wp11e1q_save($shift, ShiftKind::Speciality, $this->skin);
        expect($shift->refresh()->speciality_id)->toBe($this->skin);

        $heart = CalendarFixtures::speciality();
        expect(RosterFixtures::refused(fn () => wp11e1q_save($shift, ShiftKind::Speciality, $heart))[0])->toBe('speciality_missing')
            ->and($shift->refresh()->speciality_id)->toBe($this->skin);

        $gp = RosterFixtures::draft($this->boss, [$this->other], '2027-01-18 08:00', '2027-01-18 12:00');
        expect(RosterFixtures::refused(fn () => wp11e1q_save($gp, ShiftKind::Speciality, $this->skin))[0])->toBe('speciality_missing')
            ->and($gp->refresh()->kind)->toBe('instant_gp')
            // Back to general practice asks nothing.
            ->and(wp11e1q_save($shift, ShiftKind::InstantGp, null)->speciality_id)->toBeNull();
    });

    it('is left out of a copied week when it is missing, and named; the supervisor stays', function (): void {
        RosterFixtures::live($this->boss, [$this->expert, $this->other], values: wp11e1q_of($this->skin));
        $answer = app(CopyRosterWeek::class)->handle($this->ops, '2027-01-11', '2027-01-18', 'Same again');
        $new = DutyShift::query()->where('starts_at', '2027-01-24 02:00:00+00')->sole();

        expect($answer)->toBe(['made' => 1, 'leftOut' => [
            ['doctorName' => 'Dr. Other', 'startsAt' => '2027-01-24T08:00:00+06:00', 'reason' => 'speciality_missing'],
        ]])->and($new->members()->pluck('role', 'doctor_id')->all())->toEqual([$this->expert->id => 'duty_doctor', $this->boss->id => 'supervisor']);
    });

    it('is never given to the queue without it, even when the seat says available', function (): void {
        $shift = RosterFixtures::live($this->boss, [$this->expert, $this->other], values: wp11e1q_of($this->skin));
        $this->clock->set('2027-01-17 03:00:00');
        DB::table('duty_shift_members')->where('duty_shift_id', $shift->id)->where('role', 'duty_doctor')->update(['availability' => 'available']);
        $onDuty = fn (): array => array_column(app(DoctorsOnDuty::class)->now(ShiftKind::Speciality, $this->skin), 'doctorId');

        expect($onDuty())->toBe([$this->expert->id]);
        DB::table('doctor_specialities')->where('doctor_id', $this->expert->id)->where('speciality_id', $this->skin)->delete();
        expect($onDuty())->toBe([]);
    });

    it('has words for the refusal and for the list of a copied week, in both languages', function (string $locale): void {
        expect(trans()->hasForLocale('roster.problem.speciality_missing', $locale))->toBeTrue()
            ->and(trans()->hasForLocale('roster.left_out.speciality_missing', $locale))->toBeTrue();
    })->with(['bn', 'en']);
});

it('lets the last duty doctor of a published shift go, tells that doctor and nobody else', function (bool $bySupervisor): void {
    $shift = RosterFixtures::live($this->boss, [$this->other]);
    app(RemoveShiftMember::class)->handle($bySupervisor ? RosterFixtures::login($this->boss) : $this->ops,
        $shift, RosterFixtures::seat($shift, $this->other), RosterFixtures::version($shift), $bySupervisor ? null : 'Ill');

    expect(RosterFixtures::seat($shift, $this->other))->toBeNull()
        ->and($shift->refresh()->isLive())->toBeTrue()
        ->and(RosterFixtures::notices($this->other, 'doctor.shift_cancelled'))->toBe(1)
        ->and(DB::table('notifications')->where('user_id', '<>', $this->other->user_id)->where('template_key', 'like', 'doctor.%')->count())->toBe(0);
})->with(['by operations' => false, 'by the supervisor' => true]);
