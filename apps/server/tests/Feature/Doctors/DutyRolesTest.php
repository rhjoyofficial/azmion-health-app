<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Modules\Doctors\Actions\Roster\SetDoctorDutyRoles;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Support\AuthProblem;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\AccessFixtures;
use Tests\Support\RosterFixtures;

/*
 * An admin gives and takes the duty roles (plan-WP-11 decision 57): a fresh second step, a reason, never one's own, only
 * for an approved doctor, and never while the doctor stands on a published shift in that role.
 */

beforeEach(function (): void {
    $this->clock = RosterFixtures::boot();
    $this->admin = AccessFixtures::actor(['ADM']);
    $this->doctor = RosterFixtures::doctor([]);
    /** @param list<string> $roles */
    $this->save = function (array $roles, ?Doctor $doctor = null, ?string $expected = null, string $reason = 'Joins the night team'): void {
        $doctor ??= $this->doctor;
        app(SetDoctorDutyRoles::class)->handle($this->admin, $doctor, $roles, $expected ?? SetDoctorDutyRoles::version($doctor->user_id), $reason);
    };
    $this->held = fn (?Doctor $doctor = null): array => array_values(SetDoctorDutyRoles::held(($doctor ?? $this->doctor)->user_id));
});

it('gives and takes exactly the roles named, leaves every other role, tells the doctor and writes it down', function (): void {
    ($this->save)(['SUP', 'DUT']);
    expect(($this->held)())->toBe(['DUT', 'SUP']);
    ($this->save)(['DUT']);
    ($this->save)(['DUT']); // nothing changes

    expect(($this->held)())->toBe(['DUT'])
        ->and(DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_id', $this->doctor->user_id)->whereNull('revoked_at')->orderBy('code')->pluck('code')->all())->toBe(['DOC', 'DUT'])
        ->and(RosterFixtures::notices($this->doctor, 'doctor.duty_roles_changed'))->toBe(2);
    $audits = AccessFixtures::audits('doctor.duty_roles_changed');
    expect($audits)->toHaveCount(2)
        ->and(json_decode((string) $audits[1]->before, true))->toEqual(['is_duty_doctor' => true, 'is_supervisor' => true])
        ->and(json_decode((string) $audits[1]->after, true))->toEqual(['is_duty_doctor' => true, 'is_supervisor' => false])
        ->and($audits[1]->actor_user_id)->toBe($this->admin->id);
});

it('turns two-step back on for a new supervisor who had switched it off', function (): void {
    DB::table('user_two_factor')->where('user_id', $this->doctor->user_id)->update(['enabled' => false, 'disabled_at' => '2027-01-14 00:00:00+00', 'disabled_reason' => 'user']);
    ($this->save)(['SUP']);

    expect(DB::table('user_two_factor')->where('user_id', $this->doctor->user_id)->value('enabled'))->toBeTrue();
});

it('refuses an older page', function (): void {
    $page = SetDoctorDutyRoles::version($this->doctor->user_id);
    ($this->save)(['DUT']);

    ($this->save)(['SUP'], expected: $page);
})->throws(StaleWrite::class);

it('does not take a role while the doctor stands on a published shift in it, and names the shifts', function (): void {
    $both = RosterFixtures::doctor(['DUT', 'SUP']);
    $shift = RosterFixtures::live(RosterFixtures::doctor(['SUP']), [$both]);
    [$problem, $status, $facts] = RosterFixtures::refused(fn () => ($this->save)(['SUP'], $both));

    expect([$problem, $status, array_column($facts['shifts'], 'id')])->toBe(['on_live_shift', 409, [$shift->id]])
        ->and(($this->held)($both))->toBe(['DUT', 'SUP']);
    // The other role is free to go, and once the shift is over this one too.
    ($this->save)(['DUT'], $both);
    $this->clock->set('2027-01-17 06:00:00');
    AccessFixtures::signIn($this->admin);
    ($this->save)([], $both);
    expect(($this->held)($both))->toBe([]);
});

it('is only for an approved doctor', function (): void {
    DB::table('doctors')->where('id', $this->doctor->id)->update(['status' => 'suspended', 'is_bookable' => false]);

    expect(RosterFixtures::refused(fn () => ($this->save)(['DUT']))[0])->toBe('not_approved');
});

it('is never about oneself, also when the staff login shares the phone of the doctor', function (): void {
    DB::statement('UPDATE users d SET phone_hash = s.phone_hash, phone_enc = s.phone_enc FROM users s WHERE d.id = ? AND s.id = ?', [$this->doctor->user_id, $this->admin->id]);

    expect(RosterFixtures::refused(fn () => ($this->save)(['DUT']))[0])->toBe('own_record')
        ->and(($this->held)())->toBe([]);
});

it('needs an admin, a reason and a fresh second step', function (): void {
    expect(fn () => ($this->save)(['DUT'], reason: ' '))->toThrow(ValidationException::class)
        ->and(fn () => ($this->save)(['ADM']))->toThrow(InvalidArgumentException::class);
    AccessFixtures::signIn($this->admin, stepUp: false);
    expect(fn () => ($this->save)(['DUT']))->toThrow(AuthProblem::class);
    $this->admin = AccessFixtures::actor(['OPS']);
    expect(fn () => ($this->save)(['DUT']))->toThrow(AuthorizationException::class);
});
