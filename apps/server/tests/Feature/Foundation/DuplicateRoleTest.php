<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Foundation\Actions\DeleteCustomRole;
use App\Modules\Foundation\Actions\DuplicateRole;
use App\Modules\Foundation\Actions\GrantRole;
use App\Modules\Foundation\Actions\RevokeRole;
use App\Modules\Foundation\Models\Role;
use Illuminate\Validation\ValidationException;
use Tests\Support\AccessFixtures;

/*
 * Custom roles (plan-WP-09 decision 32): "Duplicate role" copies a staff-kind role (OPS, FIN, CE, ML, APR, HW or a
 * custom one; never ADM) into a new role: code typed by the admin (^[A-Z][A-Z0-9]{1,7}$, unique, not a system code), key
 * derived, both names, account_kind staff, is_system false, the permission set and no_health_data copied,
 * based_on_role_id = the system role the source goes back to (decision 55). Patient-side and doctor roles are never
 * copied. Delete only a custom role that was never granted (history included) and that no setting is scoped to.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = AccessFixtures::actor(['ADM']);
});

function duplicateRoleCopy(User $actor, string $source, string $code, string $reason = 'A narrower operations role'): Role
{
    return app(DuplicateRole::class)->handle($actor, AccessFixtures::role($source), $code, "নতুন {$code}", "New {$code}", $reason);
}

it('copies a staff role: grants, health flag, names, the system role it goes back to, one audit row', function (): void {
    $copy = duplicateRoleCopy($this->admin, 'CE', 'CEWEB');

    $audit = AccessFixtures::audits('role.duplicated');
    expect($copy->code)->toBe('CEWEB')
        ->and($copy->key)->toBe('custom_ceweb')
        ->and($copy->account_kind)->toBe('staff')
        ->and($copy->is_system)->toBeFalse()
        ->and($copy->has_login)->toBeTrue()
        ->and($copy->name_en)->toBe('New CEWEB')
        ->and($copy->name_bn)->toBe('নতুন CEWEB')
        ->and((bool) $copy->getAttribute('no_health_data'))->toBeTrue()
        ->and($copy->getAttribute('based_on_role_id'))->toBe(AccessFixtures::role('CE')->id)
        ->and(AccessFixtures::keys($copy))->toBe(AccessFixtures::keys('CE'))
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->subject_id)->toBe($copy->id)
        ->and($audit[0]->reason)->toBe('A narrower operations role')
        ->and(json_decode((string) $audit[0]->after, true))->toMatchArray(['code' => 'CEWEB', 'source_role_id' => AccessFixtures::role('CE')->id]);
});

it('copies a custom role and keeps the system role the source goes back to', function (): void {
    $first = duplicateRoleCopy($this->admin, 'OPS', 'OPSA');
    $second = duplicateRoleCopy($this->admin, 'OPSA', 'OPSB');

    expect($second->getAttribute('based_on_role_id'))->toBe(AccessFixtures::role('OPS')->id)
        ->and(AccessFixtures::keys($second))->toBe(AccessFixtures::keys($first));
});

it('never copies ADM, a patient-side role or a doctor role', function (string $source): void {
    $count = Role::query()->count();

    expect(AccessFixtures::problem(fn () => duplicateRoleCopy($this->admin, $source, 'COPYX')))->toBe('role_not_copyable')
        ->and(Role::query()->count())->toBe($count);
})->with(['ADM', 'PAT', 'FAD', 'CG', 'DOC', 'DUT', 'SUP', 'PU']);

it('refuses a code of the wrong shape, a code in use and a system code', function (string $code): void {
    duplicateRoleCopy($this->admin, 'FIN', 'FINA');
    $count = Role::query()->count();

    expect(AccessFixtures::problem(fn () => duplicateRoleCopy($this->admin, 'OPS', $code)))->toBeIn(['code_invalid', 'code_taken'])
        ->and(Role::query()->count())->toBe($count);
})->with(['lower', 'A', 'TOOLONGCODE', '1ABC', 'AB-C', 'FINA', 'OPS', 'ADM']);

it('asks for a fresh step-up and a reason', function (): void {
    expect(fn () => duplicateRoleCopy($this->admin, 'OPS', 'OPSR', ' '))->toThrow(ValidationException::class);

    AccessFixtures::signIn($this->admin, stepUp: false);
    expect(AccessFixtures::problem(fn () => duplicateRoleCopy($this->admin, 'OPS', 'OPSS')))->toBe('step_up_required')
        ->and(Role::query()->where('code', 'OPSS')->exists())->toBeFalse();
});

it('deletes a custom role that was never granted, with its grants and an audit row', function (): void {
    $copy = duplicateRoleCopy($this->admin, 'FIN', 'FINDEL');

    app(DeleteCustomRole::class)->handle($this->admin, $copy, 'Made by mistake');

    expect(Role::query()->whereKey($copy->id)->exists())->toBeFalse()
        ->and(AccessFixtures::keys($copy))->toBe([])
        ->and(AccessFixtures::audits('role.deleted'))->toHaveCount(1)
        ->and(AccessFixtures::audits('role.deleted')[0]->subject_id)->toBe($copy->id);
});

it('never deletes a system role, a role ever granted (also after the revoke) or a role a setting is scoped to', function (): void {
    $granted = duplicateRoleCopy($this->admin, 'FIN', 'FINUSED');
    $user = AccessFixtures::staff(['OPS'], 'Holder');
    app(GrantRole::class)->handle($user, 'FINUSED', $this->admin);
    app(RevokeRole::class)->handle($user, 'FINUSED');
    $scoped = duplicateRoleCopy($this->admin, 'FIN', 'FINSCOPE');
    app(SettingsService::class)->asSystem()->set('sessions.staff_idle_minutes', 20, SettingScope::role($scoped->id), 'Role override');

    expect(AccessFixtures::problem(fn () => app(DeleteCustomRole::class)->handle($this->admin, AccessFixtures::role('OPS'), 'No')))->toBe('role_not_deletable')
        ->and(AccessFixtures::problem(fn () => app(DeleteCustomRole::class)->handle($this->admin, $granted, 'No')))->toBe('role_in_use')
        ->and(AccessFixtures::problem(fn () => app(DeleteCustomRole::class)->handle($this->admin, $scoped, 'No')))->toBe('role_in_use')
        ->and(Role::query()->whereIn('code', ['OPS', 'FINUSED', 'FINSCOPE'])->count())->toBe(3);
});

it('duplicates and deletes through the routes, with the step-up the route asks for', function (): void {
    $this->postJson('/admin/roles', [
        'sourceRoleId' => AccessFixtures::role('OPS')->id, 'code' => 'OPSWEB', 'nameBn' => 'অপস ওয়েব', 'nameEn' => 'Ops web', 'reason' => 'Split',
    ])->assertStatus(303);
    $copy = AccessFixtures::role('OPSWEB');
    $this->postJson('/admin/roles', [
        'sourceRoleId' => AccessFixtures::role('ADM')->id, 'code' => 'ADMX', 'nameBn' => 'অ', 'nameEn' => 'A', 'reason' => 'No',
    ])->assertStatus(422)->assertJsonPath('code', 'role_not_copyable');

    $this->deleteJson("/admin/roles/{$copy->id}", ['reason' => 'Not needed'])->assertStatus(303);
    expect(Role::query()->whereKey($copy->id)->exists())->toBeFalse();

    AccessFixtures::signIn($this->admin, stepUp: false);
    $this->postJson('/admin/roles', [
        'sourceRoleId' => AccessFixtures::role('OPS')->id, 'code' => 'OPSNEW', 'nameBn' => 'অ', 'nameEn' => 'A', 'reason' => 'r',
    ])->assertForbidden()->assertJsonPath('code', 'step_up_required');
});
