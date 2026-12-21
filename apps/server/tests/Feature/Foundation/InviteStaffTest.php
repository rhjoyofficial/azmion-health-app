<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Ids\SystemActor;
use App\Models\User;
use App\Modules\Foundation\Actions\InviteStaff;
use App\Modules\Foundation\Actions\ReopenInvite;
use App\Modules\Foundation\Support\ActiveAdmins;
use App\Modules\Foundation\Support\TwoStepRoles;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\AccessFixtures;

/*
 * Inviting staff (plan-WP-09 decision 36, POST /admin/staff): ADM, a fresh step-up, a reason; the phone through BdPhone
 * (typed twice: the Form Request refuses a mismatch), display name, optional title and email, at least one staff-kind
 * role, never ADM and never a role holding foundation.roles.manage (422 `role_needs_enrolment`, review R6). One
 * transaction: the user (staff, active, two-step required, language from lang.staff_default), the staff profile, the
 * second step row (pin, on, a 24 hour enrolment window opened by the admin), each role through GrantRole, audit rows;
 * after commit the invite text message (no code, no PIN) and a notice to every admin. A not-yet-enrolled invite can be
 * opened again (ReopenInvite: a new 24 hour window, the text again).
 */

const INVITE_STAFF_PHONE = '+8801712345678';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = AccessFixtures::actor(['ADM']);
});

/** @param  list<string>  $roles */
function inviteStaff(User $actor, array $roles = ['OPS'], string $phone = '01712-345678', string $reason = 'New operations hire'): User
{
    return app(InviteStaff::class)->handle($actor, $phone, '  Rahima Akter ', 'Operations officer', 'rahima@example.com', $roles, $reason);
}

it('makes the staff account, its profile, an open enrolment window and the role grants in one save', function (): void {
    $user = inviteStaff($this->admin, ['OPS', 'FIN']);

    $profile = DB::table('staff_profiles')->where('user_id', $user->id)->first();
    $twoFactor = DB::table('user_two_factor')->where('user_id', $user->id)->first();
    expect($user->account_kind)->toBe('staff')
        ->and($user->status)->toBe('active')
        ->and($user->two_factor_required)->toBeTrue()
        ->and($user->locale)->toBe('en')
        ->and($user->phone_enc)->toBe(INVITE_STAFF_PHONE)
        ->and($user->phone_hash)->toBe(BlindIndex::of(BlindIndex::PHONE, INVITE_STAFF_PHONE))
        ->and($user->pin_hash)->toBeNull()
        ->and($profile->display_name)->toBe('Rahima Akter')
        ->and($profile->title)->toBe('Operations officer')
        ->and($profile->created_by)->toBe($this->admin->id)
        ->and($twoFactor->method)->toBe('pin')
        ->and($twoFactor->enabled)->toBeTrue()
        ->and(CarbonImmutable::parse($twoFactor->enrol_until)->equalTo(CarbonImmutable::now()->addHours(24)))->toBeTrue()
        ->and($twoFactor->enrol_opened_by)->toBe($this->admin->id)
        ->and(app(TwoStepRoles::class)->activeCodes($user->id))->toEqualCanonicalizing(['OPS', 'FIN'])
        ->and(AccessFixtures::audits('staff.invited'))->toHaveCount(1)
        ->and(AccessFixtures::audits('staff.invited')[0]->reason)->toBe('New operations hire')
        // Not an enrolled admin, and not counted as a usable admin anywhere.
        ->and(app(ActiveAdmins::class)->othersThan($this->admin->id))->toBe(0);
});

it('sends the invite text after the save (brand name, sign-in address, no code) and tells every admin', function (): void {
    inviteStaff($this->admin);

    $texts = AccessFixtures::texts(INVITE_STAFF_PHONE);
    expect($texts)->toHaveCount(1)
        ->and($texts[0])->toContain('Dorodi')
        ->and($texts[0])->toContain('24')
        ->and($texts[0])->toContain(url('/admin/sign-in'))
        ->and($texts[0])->not->toMatch('/\b\d{6}\b/')
        ->and(AccessFixtures::notices($this->admin, 'security.staff_invited'))->toBe(1);
});

it('never gives ADM, or a role that holds foundation.roles.manage, at invite', function (): void {
    $custom = AccessFixtures::customRole('OPS', 'OPSMGR');
    DB::table('role_permissions')->insert([
        'role_id' => $custom->id, 'permission_id' => DB::table('permissions')->where('key', 'foundation.roles.manage')->value('id'),
    ]);
    $users = User::query()->count();

    expect(AccessFixtures::problem(fn () => inviteStaff($this->admin, ['OPS', 'ADM'])))->toBe('role_needs_enrolment')
        ->and(AccessFixtures::problem(fn () => inviteStaff($this->admin, ['OPSMGR'])))->toBe('role_needs_enrolment')
        ->and(User::query()->count())->toBe($users)
        ->and(AccessFixtures::texts(INVITE_STAFF_PHONE))->toBe([]);
});

it('takes staff-kind roles only', function (string $code): void {
    expect(AccessFixtures::problem(fn () => inviteStaff($this->admin, [$code])))->toBe('role_not_staff');
})->with(['PAT', 'FAD', 'CG', 'DOC', 'PU']);

it('refuses a number that already holds a staff account (409 phone_in_use), not one of a patient', function (): void {
    User::factory()->kind('patient')->withPhone(INVITE_STAFF_PHONE)->create();
    inviteStaff($this->admin);

    expect(AccessFixtures::problem(fn () => inviteStaff($this->admin, ['FIN'], '+8801712345678')))->toBe('phone_in_use')
        ->and(User::query()->where('account_kind', 'staff')->where('phone_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, INVITE_STAFF_PHONE)))->count())->toBe(1);
});

it('refuses a number that is not a Bangladesh mobile number', function (): void {
    expect(AccessFixtures::problem(fn () => inviteStaff($this->admin, ['OPS'], '0123')))->toBe('phone_invalid');
});

it('asks for a fresh step-up and a reason', function (): void {
    expect(fn () => inviteStaff($this->admin, ['OPS'], '01712345678', ''))->toThrow(ValidationException::class);

    AccessFixtures::signIn($this->admin, stepUp: false);
    expect(AccessFixtures::problem(fn () => inviteStaff($this->admin)))->toBe('step_up_required')
        ->and(User::query()->where('account_kind', 'staff')->whereKeyNot(SystemActor::ID)->count())->toBe(1);
});

it('invites through POST /admin/staff, refuses a number typed differently twice, and is ADM only', function (): void {
    $body = ['phone' => '01712345678', 'phoneAgain' => '01712345679', 'displayName' => 'Rahima Akter', 'title' => null,
        'email' => null, 'roles' => ['OPS'], 'reason' => 'New hire'];

    $this->postJson('/admin/staff', $body)->assertStatus(422)->assertJsonValidationErrors('phoneAgain');
    $this->postJson('/admin/staff', ['phoneAgain' => '01712345678'] + $body)->assertStatus(303);
    $this->postJson('/admin/staff', ['phoneAgain' => '01712345678'] + $body)->assertStatus(409)->assertJsonPath('code', 'phone_in_use');

    AccessFixtures::actor(['OPS']);
    $this->postJson('/admin/staff', ['phone' => '01812345678', 'phoneAgain' => '01812345678'] + $body)->assertForbidden();

    expect(DB::table('staff_profiles')->where('display_name', 'Rahima Akter')->count())->toBe(1);
});

it('opens a new 24 hour window for an invite that was never enrolled, and sends the text again', function (): void {
    $user = inviteStaff($this->admin);
    $this->clock->advance('30 hours');
    AccessFixtures::signIn($this->admin);

    app(ReopenInvite::class)->handle($this->admin, $user, 'Missed the first text');

    $twoFactor = DB::table('user_two_factor')->where('user_id', $user->id)->first();
    expect(CarbonImmutable::parse($twoFactor->enrol_until)->equalTo(CarbonImmutable::now()->addHours(24)))->toBeTrue()
        ->and($twoFactor->enrol_opened_by)->toBe($this->admin->id)
        ->and(AccessFixtures::texts(INVITE_STAFF_PHONE))->toHaveCount(2)
        ->and(AccessFixtures::audits('staff.invite_reopened'))->toHaveCount(1);
});

it('does not reopen an account whose second step is enrolled', function (): void {
    $enrolled = AccessFixtures::staff(['OPS']);

    expect(AccessFixtures::problem(fn () => app(ReopenInvite::class)->handle($this->admin, $enrolled, 'No')))->toBe('not_an_open_invite');
});
