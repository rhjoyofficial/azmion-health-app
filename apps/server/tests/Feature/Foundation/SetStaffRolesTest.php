<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Foundation\Actions\SetStaffRoles;
use App\Modules\Foundation\Support\TwoStepRoles;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\AccessFixtures;

/*
 * Roles of a staff user (plan-WP-09 decision 37, PUT /admin/staff/{user}/roles): ADM, a fresh step-up, a reason and the
 * set version of the roles the page showed (ETag::ofSet('staff_roles', ...), compared after the locks). The requested
 * set is diffed with the active unscoped grants; RevokeRole and GrantRole do the work in one outer transaction (the
 * last-admin guard holds). Never one's own roles (403 cannot_change_own_roles); PAT, FAD and CG are WP-08's (403
 * role_managed_by_accounts); any other non-staff code 422 role_not_staff; ADM or a role holding foundation.roles.manage
 * only to a user whose second step is enrolled (422 second_step_not_enrolled); an ADM grant tells every admin. The races
 * are in Wp09RaceTest (Access).
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = AccessFixtures::actor(['ADM']);
    $this->target = AccessFixtures::staff(['OPS'], 'Target Staff');
});

/** @param  list<string>  $codes */
function setStaffRoles(User $actor, User $target, array $codes, ?string $version = null, string $reason = 'Moved to finance'): void
{
    app(SetStaffRoles::class)->handle($actor, $target, $codes, $version ?? AccessFixtures::rolesVersion($target), $reason);
}

function setStaffRolesCodes(User $user): array
{
    $codes = app(TwoStepRoles::class)->activeCodes($user->id);
    sort($codes);

    return $codes;
}

it('grants the new roles and revokes the dropped ones, with an audit row naming both and the reason', function (): void {
    $before = AccessFixtures::rolesVersion($this->target);

    setStaffRoles($this->admin, $this->target, ['FIN', 'CE']);

    $audit = AccessFixtures::audits('staff.roles_changed');
    expect(setStaffRolesCodes($this->target))->toBe(['CE', 'FIN'])
        ->and(AccessFixtures::rolesVersion($this->target))->not->toBe($before)
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->subject_id)->toBe($this->target->id)
        ->and($audit[0]->reason)->toBe('Moved to finance')
        ->and(json_decode((string) $audit[0]->after, true))->toMatchArray(['added' => ['CE', 'FIN'], 'removed' => ['OPS']]);
});

it('refuses a save from a page whose roles changed meanwhile, and changes nothing', function (): void {
    $opened = AccessFixtures::rolesVersion($this->target);
    setStaffRoles($this->admin, $this->target, ['OPS', 'FIN']);

    expect(AccessFixtures::problem(fn () => setStaffRoles($this->admin, $this->target, ['CE'], $opened)))->toBe(StaleWrite::CODE)
        ->and(setStaffRolesCodes($this->target))->toBe(['FIN', 'OPS']);
});

it('never changes the own roles of the admin', function (): void {
    expect(AccessFixtures::problem(fn () => setStaffRoles($this->admin, $this->admin, ['ADM', 'OPS'])))->toBe('cannot_change_own_roles')
        ->and(setStaffRolesCodes($this->admin))->toBe(['ADM']);
});

it('leaves the patient-side roles to WP-08 and refuses other non-staff roles', function (string $code, string $problem): void {
    expect(AccessFixtures::problem(fn () => setStaffRoles($this->admin, $this->target, ['OPS', $code])))->toBe($problem)
        ->and(setStaffRolesCodes($this->target))->toBe(['OPS']);
})->with([
    ['PAT', 'role_managed_by_accounts'],
    ['FAD', 'role_managed_by_accounts'],
    ['CG', 'role_managed_by_accounts'],
    ['DOC', 'role_not_staff'],
    ['PU', 'role_not_staff'],
    ['NOSUCH', 'unknown_role'],
]);

it('gives ADM only to a user whose second step is enrolled, and then tells every admin', function (): void {
    AccessFixtures::notEnrolled($this->target, $this->admin);
    expect(AccessFixtures::problem(fn () => setStaffRoles($this->admin, $this->target, ['OPS', 'ADM'])))->toBe('second_step_not_enrolled')
        ->and(setStaffRolesCodes($this->target))->toBe(['OPS']);

    $enrolled = AccessFixtures::staff(['OPS'], 'Enrolled Staff');
    setStaffRoles($this->admin, $enrolled, ['OPS', 'ADM']);

    expect(setStaffRolesCodes($enrolled))->toBe(['ADM', 'OPS'])
        ->and(AccessFixtures::notices($this->admin, 'security.admin_role_granted'))->toBe(1);
});

it('gives a role holding foundation.roles.manage only to an enrolled user', function (): void {
    $custom = AccessFixtures::customRole('OPS', 'OPSMGR');
    DB::table('role_permissions')->insert([
        'role_id' => $custom->id, 'permission_id' => DB::table('permissions')->where('key', 'foundation.roles.manage')->value('id'),
    ]);
    AccessFixtures::notEnrolled($this->target, $this->admin);

    expect(AccessFixtures::problem(fn () => setStaffRoles($this->admin, $this->target, ['OPSMGR'])))->toBe('second_step_not_enrolled');
});

it('never takes ADM from the last admin who can sign in (409 last_admin)', function (): void {
    $other = AccessFixtures::staff(['ADM'], 'Other Admin');
    // The actor's own second step is not enrolled now, so the other admin is the last one who can sign in.
    AccessFixtures::notEnrolled($this->admin, $other);

    expect(AccessFixtures::problem(fn () => setStaffRoles($this->admin, $other, ['OPS'])))->toBe('last_admin')
        ->and(setStaffRolesCodes($other))->toBe(['ADM']);
});

it('asks for a fresh step-up and a reason', function (): void {
    expect(fn () => setStaffRoles($this->admin, $this->target, ['FIN'], null, ''))->toThrow(ValidationException::class);

    AccessFixtures::signIn($this->admin, stepUp: false);
    expect(AccessFixtures::problem(fn () => setStaffRoles($this->admin, $this->target, ['FIN'])))->toBe('step_up_required')
        ->and(setStaffRolesCodes($this->target))->toBe(['OPS']);
});

it('saves through PUT /admin/staff/{user}/roles and answers an old page with stale_write', function (): void {
    $url = "/admin/staff/{$this->target->id}/roles";
    $opened = AccessFixtures::rolesVersion($this->target);

    $this->putJson($url, ['roles' => ['FIN'], 'rolesVersion' => $opened, 'reason' => 'Finance'])->assertStatus(303);
    $this->putJson($url, ['roles' => ['CE'], 'rolesVersion' => $opened, 'reason' => 'Old page'])->assertStatus(409)->assertJsonPath('code', StaleWrite::CODE);
    $this->putJson("/admin/staff/{$this->admin->id}/roles", ['roles' => ['OPS'], 'rolesVersion' => AccessFixtures::rolesVersion($this->admin), 'reason' => 'Self'])
        ->assertForbidden()->assertJsonPath('code', 'cannot_change_own_roles');

    expect(setStaffRolesCodes($this->target))->toBe(['FIN']);
});
