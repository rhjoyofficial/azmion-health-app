<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use App\Modules\Doctors\Models\ScheduleException;
use App\Modules\Doctors\Policies\DoctorAdminPolicy;
use App\Modules\Doctors\Policies\DoctorApplicationPolicy;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Payments\Models\DoctorFeeOffer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;

/*
 * Who may do what with a doctor and with a duty shift (plan-WP-11 decisions 4, 42, 45, 52 and the route table; piece
 * 1K-b). An answer is 200, 403 (seen, but not allowed) or 404 (as if it were not there).
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

function wp11kb_answer(User $user, string $ability, mixed ...$subjects): int
{
    $answer = Gate::forUser($user)->inspect($ability, $subjects);

    return $answer->allowed() ? 200 : ($answer->status() ?? 403);
}

/** A doctor with these roles and a seat on the shift. @param list<string> $roles */
function wp11kb_seat(DutyShift $shift, array $roles, string $role = 'duty_doctor'): DutyShiftMember
{
    $doctor = Doctor::factory()->create(['user_id' => FactorsFixtures::user($roles, kind: 'doctor')->id]);

    return DutyShiftMember::factory()->create(['duty_shift_id' => $shift->id, 'doctor_id' => $doctor->id, 'role' => $role]);
}

/** @param array<string, mixed> $values */
function wp11kb_shift(array $values = []): DutyShift
{
    return DutyShift::factory()->create([
        'starts_at' => '2027-01-20 03:00:00+00', 'ends_at' => '2027-01-20 07:00:00+00', 'published_at' => '2027-01-10 03:00:00+00', ...$values,
    ]);
}

describe('the doctor page of the admin panel', function (): void {
    it('opens to the seven keys of the menu item and gives each role its own tabs', function (string $role, array $tabs): void {
        $staff = FactorsFixtures::user([$role], kind: 'staff');
        $doctor = Doctor::factory()->create();
        $seen = array_values(array_filter(array_keys(DoctorAdminPolicy::TABS), fn (string $tab): bool => wp11kb_answer($staff, 'viewTab', $doctor, $tab) === 200));

        expect($seen)->toBe($tabs)
            ->and(app(DoctorAdminPolicy::class)->tabsFor($staff, $doctor))->toBe($tabs)
            ->and(wp11kb_answer($staff, 'view', $doctor))->toBe($tabs === [] ? 404 : 200)
            ->and(wp11kb_answer($staff, 'viewAny', Doctor::class))->toBe($tabs === [] ? 403 : 200)
            ->and(wp11kb_answer($staff, 'viewTab', $doctor, 'secrets'))->toBe(404);
    })->with([
        'an admin' => ['ADM', ['profile', 'credentials', 'fees', 'schedule', 'duty', 'history']],
        'the medical lead' => ['ML', ['profile', 'credentials', 'duty', 'history']],
        'operations' => ['OPS', ['schedule', 'duty', 'history']],
        'finance' => ['FIN', []],
    ]);

    it('is no page for a supervisor, who holds the roster key as a doctor, nor for the doctor', function (): void {
        $supervisor = Doctor::factory()->create(['user_id' => FactorsFixtures::user(['DOC', 'SUP'], kind: 'doctor')->id]);

        expect($supervisor->user->can(PermissionKeys::DOCTOR_ROSTER_MANAGE))->toBeTrue()
            ->and(wp11kb_answer($supervisor->user, 'view', $supervisor))->toBe(404)
            ->and(wp11kb_answer($supervisor->user, 'viewTab', $supervisor, 'duty'))->toBe(404);
    });

    it('does not find an erased application', function (): void {
        $doctor = Doctor::factory()->create(['status' => 'rejected', 'is_bookable' => false]);
        $doctor->erased_at = CarbonImmutable::now();
        $admin = FactorsFixtures::user(['ADM'], kind: 'staff');

        expect(wp11kb_answer($admin, 'view', $doctor))->toBe(404)
            ->and(wp11kb_answer($admin, 'viewTab', $doctor, 'history'))->toBe(404);
    });
});

describe('the own application', function (): void {
    it('opens by its status, to its owner alone', function (string $status, array $allowed): void {
        $doctor = Doctor::factory()->create(['status' => $status, 'is_bookable' => false]);
        $answers = array_map(fn (string $ability): int => wp11kb_answer($doctor->user, $ability), array_keys(DoctorApplicationPolicy::ABILITIES));

        expect(array_combine(array_keys(DoctorApplicationPolicy::ABILITIES), $answers))->toBe([
            'doctor_application_view' => 200,
            'doctor_application_edit' => in_array('edit', $allowed, true) ? 200 : 404,
            'doctor_application_submit' => in_array('edit', $allowed, true) ? 200 : 404,
            'doctor_application_withdraw' => in_array('withdraw', $allowed, true) ? 200 : 404,
            'doctor_consent_give' => in_array('consent', $allowed, true) ? 200 : 404,
        ]);
    })->with([
        'a draft' => ['draft', ['edit', 'withdraw']],
        'sent' => ['applied', []],
        'under review' => ['under_review', []],
        'more information asked' => ['changes_requested', ['edit']],
        'rejected, before the day to apply again' => ['rejected', []],
        'approved' => ['approved', ['consent']],
        'suspended' => ['suspended', ['consent']],
        'left' => ['left', []],
    ]);

    it('is not found for a login without one, for staff and for a patient', function (): void {
        Doctor::factory()->create(['status' => 'draft', 'is_bookable' => false]);
        foreach ([FactorsFixtures::user(['DOC'], kind: 'doctor'), FactorsFixtures::user(['ADM'], kind: 'staff'), FactorsFixtures::user(['PAT'])] as $user) {
            foreach (array_keys(DoctorApplicationPolicy::ABILITIES) as $ability) {
                expect(wp11kb_answer($user, $ability))->toBe(404);
            }
        }
    });

    it('lets a doctor agree for the own record only: no other doctor and no other role', function (): void {
        $doctor = Doctor::factory()->create(['status' => 'approved']);
        $other = Doctor::factory()->create(['status' => 'approved']);

        expect(wp11kb_answer($doctor->user, 'doctor_consent_give', $doctor))->toBe(200)
            ->and(wp11kb_answer($other->user, 'doctor_consent_give', $doctor))->toBe(404);
        $roles = DB::table('roles')->whereNotNull('account_kind')->pluck('code');
        expect(count($roles))->toBeGreaterThan(12);
        foreach ($roles as $role) {
            $user = FactorsFixtures::user([$role]);
            expect([$role, wp11kb_answer($user, 'doctor_consent_give'), wp11kb_answer($user, 'doctor_consent_give', $doctor)])->toBe([$role, 404, 404]);
        }
    });
});

describe('the rules a group still writes', function (): void {
    it('answer no to everybody until then', function (): void {
        $doctor = Doctor::factory()->create(['user_id' => FactorsFixtures::user(['DOC'], kind: 'doctor')->id]);
        $admin = FactorsFixtures::user(['ADM'], kind: 'staff');
        foreach ([$doctor->user, $admin] as $user) {
            // Group C wrote this one (decision 30): the own page of a doctor, and not there for anybody else.
            expect(wp11kb_answer($user, 'viewOwn', DoctorFeeOffer::class))->toBe($user->is($admin) ? 404 : 200)
                ->and(wp11kb_answer($user, 'delete', ScheduleException::factory()->create(['doctor_id' => $doctor->id])))->toBe(403);
        }
    });
});

describe('a duty shift', function (): void {
    it('is planned by operations, the medical lead and an admin, never by a supervisor or finance', function (): void {
        $shift = wp11kb_shift();
        $supervisor = wp11kb_seat($shift, ['DOC', 'SUP'], 'supervisor')->doctor->user;

        foreach (['OPS' => 200, 'ML' => 200, 'ADM' => 200, 'FIN' => 404] as $role => $answer) {
            $staff = FactorsFixtures::user([$role], kind: 'staff');
            expect([$role, wp11kb_answer($staff, 'manage', DutyShift::class), wp11kb_answer($staff, 'manage', $shift), wp11kb_answer($staff, 'manageMembers', $shift)])
                ->toBe([$role, $answer, $answer, $answer]);
        }
        expect(wp11kb_answer($supervisor, 'manage', $shift))->toBe(404)
            ->and(wp11kb_answer($supervisor, 'manage', DutyShift::class))->toBe(404);
    });

    it('lets its supervisor change the members, not the own seat, and no other shift, draft or cancelled one', function (): void {
        $shift = wp11kb_shift();
        $own = wp11kb_seat($shift, ['DOC', 'SUP'], 'supervisor');
        $member = wp11kb_seat($shift, ['DOC', 'DUT']);
        $user = $own->doctor->user;
        $elsewhere = wp11kb_shift(['starts_at' => '2027-01-21 03:00:00+00', 'ends_at' => '2027-01-21 07:00:00+00']);
        $foreign = wp11kb_seat($elsewhere, ['DOC', 'DUT']);
        $draft = wp11kb_shift(['starts_at' => '2027-01-22 03:00:00+00', 'ends_at' => '2027-01-22 07:00:00+00', 'published_at' => null]);
        $gone = wp11kb_shift(['starts_at' => '2027-01-23 03:00:00+00', 'ends_at' => '2027-01-23 07:00:00+00', 'status' => 'cancelled', 'cancelled_at' => '2027-01-12 03:00:00+00']);
        foreach ([$draft, $gone] as $other) {
            DutyShiftMember::factory()->supervisor()->create(['duty_shift_id' => $other->id, 'doctor_id' => $own->doctor_id]);
        }

        expect(wp11kb_answer($user, 'manageMembers', $shift))->toBe(200)
            ->and(wp11kb_answer($user, 'manageMembers', $shift, $member))->toBe(200)
            ->and(wp11kb_answer($user, 'manageMembers', $shift, $own))->toBe(403)
            ->and(wp11kb_answer($user, 'manageMembers', $shift, $foreign))->toBe(404)
            ->and(wp11kb_answer($user, 'manageMembers', $elsewhere))->toBe(404)
            ->and(wp11kb_answer($user, 'manageMembers', $draft))->toBe(404)
            ->and(wp11kb_answer($user, 'manageMembers', $gone))->toBe(404)
            ->and(wp11kb_answer($member->doctor->user, 'manageMembers', $shift))->toBe(404);
    });

    it('needs the supervisor role as well as the seat', function (): void {
        $shift = wp11kb_shift();
        $seat = wp11kb_seat($shift, ['DOC', 'DUT'], 'supervisor');

        expect(wp11kb_answer($seat->doctor->user, 'manageMembers', $shift))->toBe(404);
    });

    it('never lets anybody decide an own request, also through another login', function (): void {
        $shift = wp11kb_shift();
        $supervisor = wp11kb_seat($shift, ['DOC', 'SUP'], 'supervisor');
        $member = wp11kb_seat($shift, ['DOC', 'DUT']);
        $staff = AccessFixtures::staff(['OPS']);
        $twin = Doctor::factory()->create(['user_id' => User::factory()->kind('doctor')->sample()->withPhone($staff->phone_enc)->create()->id]);
        $twinSeat = DutyShiftMember::factory()->create(['duty_shift_id' => $shift->id, 'doctor_id' => $twin->id]);
        $ask = fn (DutyShiftMember $of): DutyShiftSwapRequest => DutyShiftSwapRequest::factory()->create(['duty_shift_member_id' => $of->id]);
        [$ofSupervisor, $ofMember, $ofTwin] = [$ask($supervisor), $ask($member), $ask($twinSeat)];

        expect(wp11kb_answer($supervisor->doctor->user, 'manageMembers', $shift, $ofSupervisor))->toBe(403)
            ->and(wp11kb_answer($supervisor->doctor->user, 'manageMembers', $shift, $ofMember))->toBe(200)
            ->and(wp11kb_answer($staff, 'manageMembers', $shift, $ofSupervisor))->toBe(200)
            ->and(wp11kb_answer($staff, 'manageMembers', $shift, $ofTwin))->toBe(403);
    });

    it('is seen by its members once it is published; the page opens to every duty doctor and nobody else', function (): void {
        $shift = wp11kb_shift();
        $member = wp11kb_seat($shift, ['DOC', 'DUT'])->doctor->user;
        $draft = wp11kb_shift(['starts_at' => '2027-01-22 03:00:00+00', 'ends_at' => '2027-01-22 07:00:00+00', 'published_at' => null]);
        $planned = wp11kb_seat($draft, ['DOC', 'DUT'])->doctor->user;
        $retired = wp11kb_seat($shift, ['DOC'])->doctor->user;
        $plain = Doctor::factory()->create(['user_id' => FactorsFixtures::user(['DOC'], kind: 'doctor')->id])->user;

        expect(wp11kb_answer($member, 'viewOwn', $shift))->toBe(200)
            ->and(wp11kb_answer($planned, 'viewOwn', $draft))->toBe(404)
            ->and(wp11kb_answer($planned, 'viewOwn', $shift))->toBe(404)
            ->and(wp11kb_answer($planned, 'viewOwn', DutyShift::class))->toBe(200)
            ->and(wp11kb_answer($retired, 'viewOwn', DutyShift::class))->toBe(200)
            ->and(wp11kb_answer($plain, 'viewOwn', DutyShift::class))->toBe(404)
            ->and(wp11kb_answer(FactorsFixtures::user(['OPS'], kind: 'staff'), 'viewOwn', DutyShift::class))->toBe(404);
    });

    it('is offered for a swap by a member before it starts', function (): void {
        $shift = wp11kb_shift();
        $member = wp11kb_seat($shift, ['DOC', 'DUT'])->doctor->user;
        $other = wp11kb_seat(wp11kb_shift(), ['DOC', 'DUT'])->doctor->user;

        expect(wp11kb_answer($member, 'requestSwap', $shift))->toBe(200)
            ->and(wp11kb_answer($other, 'requestSwap', $shift))->toBe(404)
            ->and(wp11kb_answer(wp11kb_seat($shift, ['DOC'])->doctor->user, 'requestSwap', $shift))->toBe(403)
            ->and(wp11kb_answer(FactorsFixtures::user(['ADM'], kind: 'staff'), 'requestSwap', $shift))->toBe(404);
        $this->clock->set(CarbonImmutable::parse('2027-01-20 02:59:59', 'UTC'));
        expect(wp11kb_answer($member, 'requestSwap', $shift))->toBe(200);
        $this->clock->set(CarbonImmutable::parse('2027-01-20 03:00:00', 'UTC'));
        expect(wp11kb_answer($member, 'requestSwap', $shift))->toBe(403);
    });

    it('has a swap request only the named colleague answers and only the one who asked takes back', function (): void {
        $shift = wp11kb_shift();
        $seat = wp11kb_seat($shift, ['DOC', 'DUT']);
        $colleague = Doctor::factory()->create(['user_id' => FactorsFixtures::user(['DOC', 'DUT'], kind: 'doctor')->id]);
        $request = DutyShiftSwapRequest::factory()->with($colleague)->create(['duty_shift_member_id' => $seat->id]);
        $open = DutyShiftSwapRequest::factory()->create(['duty_shift_member_id' => wp11kb_seat($shift, ['DOC', 'DUT'])->id]);
        $elsewhere = wp11kb_shift();

        expect(wp11kb_answer($colleague->user, 'answerSwap', $shift, $request))->toBe(200)
            ->and(wp11kb_answer($colleague->user, 'answerSwap', $elsewhere, $request))->toBe(404)
            ->and(wp11kb_answer($colleague->user, 'answerSwap', $shift, $open))->toBe(404)
            ->and(wp11kb_answer($seat->doctor->user, 'answerSwap', $shift, $request))->toBe(404)
            ->and(wp11kb_answer($seat->doctor->user, 'withdrawSwap', $shift, $request))->toBe(200)
            ->and(wp11kb_answer($seat->doctor->user, 'withdrawSwap', $elsewhere, $request))->toBe(404)
            ->and(wp11kb_answer($colleague->user, 'withdrawSwap', $shift, $request))->toBe(404);
    });
});
