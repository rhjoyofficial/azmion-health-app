<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Foundation\Actions\UpdateRolePermissions;
use App\Modules\Foundation\Support\PermissionSet;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\AccessFixtures;
use Tests\Support\AdminGrants;
use Tests\Support\SettingsFixtures;

/*
 * Editing a permission set (plan-WP-09 decision 33, AD-07): UpdateRolePermissions takes the keys to ADD and the keys to
 * REMOVE and the role's version, never the full list. ADM is never edited (decision 29). The two alias pairs are written
 * together. A changed grant moves the role's version (ETag::touch: grants are child rows the row trigger does not see),
 * so an open form is stale in the three cases of 18 Dec 2026. One audit row with the keys in clear, the permission cache
 * flushed after commit, a notice to every admin. The ceiling is RoleCeilingTest, the protected keys
 * ProtectedPermissionsTest.
 */

const ROLE_PERMS_SHARED_PROPS = ['errors', 'brand', 'prefs', 'auth', 'sampleMode', 'sidebar', 'sessionTimeout', 'notices', 'stepUp', 'problem', 'pickedPerson'];

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = AccessFixtures::actor(['ADM']);
});

function rolePermsSave(User $actor, string $code, array $add, array $remove, ?string $version = null, string $reason = 'Operations need it'): string
{
    $role = AccessFixtures::role($code);

    return app(UpdateRolePermissions::class)->handle($actor, $role, $add, $remove, $version ?? AccessFixtures::version($role), $reason);
}

it('adds and removes keys, moves the version and writes one audit row with the keys in clear', function (): void {
    $before = AccessFixtures::version('OPS');
    expect(AccessFixtures::keys('OPS'))->toContain('accounts.dependants.manage')->not->toContain('foundation.backups.read_status');

    $after = rolePermsSave($this->admin, 'OPS', ['foundation.backups.read_status'], ['accounts.dependants.manage']);

    $audit = AccessFixtures::audits('role.permissions_changed');
    expect(AccessFixtures::keys('OPS'))->toContain('foundation.backups.read_status')->not->toContain('accounts.dependants.manage')
        ->and($after)->not->toBe($before)
        ->and($after)->toBe(AccessFixtures::version('OPS'))
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->subject_type)->toBe('roles')
        ->and($audit[0]->subject_id)->toBe(AccessFixtures::role('OPS')->id)
        ->and($audit[0]->reason)->toBe('Operations need it')
        ->and(json_decode((string) $audit[0]->after, true))->toMatchArray([
            'added' => ['foundation.backups.read_status'],
            'removed' => ['accounts.dependants.manage'],
        ]);
});

it('writes the two keys of an alias pair together, both ways', function (): void {
    rolePermsSave($this->admin, 'OPS', ['admin.web_pages.edit'], []);
    rolePermsSave($this->admin, 'CE', [], ['web.pages.edit']);

    expect(AccessFixtures::keys('OPS'))->toContain('admin.web_pages.edit', 'web.pages.edit')
        ->and(AccessFixtures::keys('CE'))->not->toContain('admin.web_pages.edit')
        ->and(AccessFixtures::keys('CE'))->not->toContain('web.pages.edit');
});

it('never edits the admin role (fixed by the matrix) and writes nothing', function (): void {
    $keys = AccessFixtures::keys('ADM');
    $version = AccessFixtures::version('ADM');

    $problem = AccessFixtures::problem(fn () => rolePermsSave($this->admin, 'ADM', [], ['foundation.backups.read_status']));

    expect($problem)->toBe('role_not_editable')
        ->and(AccessFixtures::keys('ADM'))->toBe($keys)
        ->and(AccessFixtures::version('ADM'))->toBe($version)
        ->and(AccessFixtures::audits('role.permissions_changed'))->toBe([]);
});

it('refuses a key that is not in the catalogue and writes nothing', function (): void {
    $keys = AccessFixtures::keys('OPS');

    $problem = AccessFixtures::problem(fn () => rolePermsSave($this->admin, 'OPS', ['foundation.backups.read_status', 'made.up.key'], []));

    expect($problem)->toBe('unknown_permission')
        ->and(AccessFixtures::keys('OPS'))->toBe($keys);
});

it('treats adding a held key or removing a missing one as no change: no error, no version move, no audit row', function (): void {
    $version = AccessFixtures::version('OPS');
    $keys = AccessFixtures::keys('OPS');

    $returned = rolePermsSave($this->admin, 'OPS', ['accounts.dependants.manage'], ['foundation.backups.read_status']);

    expect($returned)->toBe($version)
        ->and(AccessFixtures::version('OPS'))->toBe($version)
        ->and(AccessFixtures::keys('OPS'))->toBe($keys)
        ->and(AccessFixtures::audits('role.permissions_changed'))->toBe([]);
});

it('stale case 1: after another admin added a key, a save from the page opened before it is refused and writes nothing', function (): void {
    $opened = AccessFixtures::version('OPS');
    $other = AccessFixtures::staff(['ADM'], 'Second Admin');
    rolePermsSave($other, 'OPS', ['foundation.backups.read_status'], []);
    $keys = AccessFixtures::keys('OPS');

    $problem = AccessFixtures::problem(fn () => rolePermsSave($this->admin, 'OPS', [], ['accounts.dependants.manage'], $opened));

    expect($problem)->toBe(StaleWrite::CODE)
        ->and(AccessFixtures::keys('OPS'))->toBe($keys);
});

it('stale case 2: after the catalogue seeder added a grant for a new key, the page opened before it is stale', function (): void {
    // A key OPS is granted by the matrix, taken out of the database as if it were new in the file (child rows only:
    // the role's version does not move here), then put back by the seeder, which touches every role it granted.
    AdminGrants::unguarded(function (): void {
        $id = DB::table('permissions')->where('key', 'admin.reports.run')->value('id');
        DB::table('role_permissions')->where('permission_id', $id)->delete();
        DB::table('permissions')->where('id', $id)->delete();
    });
    $opened = AccessFixtures::version('OPS');

    $this->seed(PermissionCatalogueSeeder::class);

    expect(AccessFixtures::keys('OPS'))->toContain('admin.reports.run')
        ->and(AccessFixtures::problem(fn () => rolePermsSave($this->admin, 'OPS', [], ['accounts.dependants.manage'], $opened)))->toBe(StaleWrite::CODE)
        ->and(AccessFixtures::keys('OPS'))->toContain('accounts.dependants.manage');
});

it('stale case 3: a seeder run that changes no grant leaves the version, so an open form still saves', function (): void {
    $opened = AccessFixtures::version('OPS');

    $this->seed(PermissionCatalogueSeeder::class);

    expect(AccessFixtures::version('OPS'))->toBe($opened)
        ->and(AccessFixtures::problem(fn () => rolePermsSave($this->admin, 'OPS', ['foundation.backups.read_status'], [], $opened)))->toBeNull()
        ->and(AccessFixtures::keys('OPS'))->toContain('foundation.backups.read_status');
});

it('flushes the permission cache after the save, so a holder of the role gets the new key at once', function (): void {
    $ops = AccessFixtures::staff(['OPS'], 'Operations One');
    expect(app(PermissionSet::class)->permissionsFor($ops))->not->toContain('foundation.backups.read_status');

    rolePermsSave($this->admin, 'OPS', ['foundation.backups.read_status'], []);

    expect(app(PermissionSet::class)->permissionsFor($ops))->toContain('foundation.backups.read_status');
});

it('tells every active admin after every permission-set change', function (): void {
    $other = AccessFixtures::staff(['ADM'], 'Second Admin');

    rolePermsSave($this->admin, 'OPS', ['foundation.backups.read_status'], []);

    expect(AccessFixtures::notices($this->admin, 'security.role_permissions_changed'))->toBe(1)
        ->and(AccessFixtures::notices($other, 'security.role_permissions_changed'))->toBe(1);
});

it('asks the Action for a fresh step-up and a reason, and writes nothing without them', function (): void {
    $keys = AccessFixtures::keys('OPS');

    $noReason = fn () => rolePermsSave($this->admin, 'OPS', ['foundation.backups.read_status'], [], null, '   ');
    expect(fn () => $noReason())->toThrow(ValidationException::class);

    AccessFixtures::signIn($this->admin, stepUp: false);
    expect(AccessFixtures::problem(fn () => rolePermsSave($this->admin, 'OPS', ['foundation.backups.read_status'], [])))->toBe('step_up_required')
        ->and(AccessFixtures::keys('OPS'))->toBe($keys);
});

it('saves through PUT /admin/roles/{role}/permissions, and refuses an old page, a missing step-up and a non-admin', function (): void {
    $role = AccessFixtures::role('OPS');
    $url = "/admin/roles/{$role->id}/permissions";
    $body = ['add' => ['foundation.backups.read_status'], 'remove' => [], 'version' => AccessFixtures::version($role), 'reason' => 'Needed'];

    $this->putJson($url, $body)->assertStatus(303);
    expect(AccessFixtures::keys('OPS'))->toContain('foundation.backups.read_status');

    // The page's version is old now.
    $this->putJson($url, ['add' => [], 'remove' => ['accounts.dependants.manage']] + $body)->assertStatus(409)->assertJsonPath('code', StaleWrite::CODE);
    $this->putJson($url, ['add' => [], 'remove' => ['accounts.dependants.manage'], 'version' => AccessFixtures::version($role), 'reason' => ''])->assertStatus(422);

    AccessFixtures::signIn($this->admin, stepUp: false);
    $this->putJson($url, ['add' => [], 'remove' => ['accounts.dependants.manage'], 'version' => AccessFixtures::version($role), 'reason' => 'r'])
        ->assertForbidden()->assertJsonPath('code', 'step_up_required');

    AccessFixtures::actor(['OPS']);
    $this->putJson($url, ['add' => [], 'remove' => ['accounts.dependants.manage'], 'version' => AccessFixtures::version($role), 'reason' => 'r'])->assertForbidden();
    $this->getJson('/admin/roles')->assertForbidden();

    expect(AccessFixtures::keys('OPS'))->toContain('accounts.dependants.manage');
});

it('shows AD-07: every role with a login, newest list shape, and the duplicate URL', function (): void {
    $response = $this->withHeaders(SettingsFixtures::inertia())->get('/admin/roles?limit=100');
    $response->assertOk();
    $props = $response->json('props');
    $codes = collect($props['roles']['data'])->pluck('code');

    expect($response->json('component'))->toBe('admin/roles/index')
        ->and(array_keys(array_diff_key($props, array_flip(ROLE_PERMS_SHARED_PROPS))))->toEqualCanonicalizing(['roles', 'actions'])
        ->and($codes->all())->toContain('PAT', 'OPS', 'CE', 'ML', 'ADM', 'APR')
        ->and($codes->all())->not->toContain('DEP')
        ->and(array_keys($props['roles']['data'][0]))->toEqualCanonicalizing(['id', 'code', 'nameBn', 'nameEn', 'accountKind', 'isSystem', 'holderCount', 'showUrl'])
        ->and(collect($props['roles']['data'])->firstWhere('code', 'ADM')['holderCount'])->toBe(1)
        ->and($props['actions']['duplicate'])->toBe(url('/admin/roles'));
});

it('shows a role: ADM read-only, health keys outside the ceiling marked, sign-in keys protected', function (): void {
    $page = function (string $code): array {
        $response = $this->withHeaders(SettingsFixtures::inertia())->get('/admin/roles/'.AccessFixtures::role($code)->id);
        $response->assertOk();
        expect($response->json('component'))->toBe('admin/roles/show');

        return $response->json('props');
    };

    $ce = $page('CE');
    $adm = $page('ADM');
    $rows = collect($ce['permissions'])->keyBy('key');

    expect(array_keys(array_diff_key($ce, array_flip(ROLE_PERMS_SHARED_PROPS))))->toEqualCanonicalizing(['role', 'version', 'permissions', 'write', 'actions'])
        ->and(array_keys($ce['role']))->toEqualCanonicalizing(['id', 'code', 'nameBn', 'nameEn', 'accountKind', 'isSystem', 'holderCount', 'showUrl', 'basedOn', 'noHealthData', 'isFixed'])
        ->and(array_keys($rows['foundation.audit.read']))->toEqualCanonicalizing(['key', 'label', 'module', 'granted', 'touchesHealthData', 'protected', 'outsideCeiling', 'letter'])
        ->and($ce['version'])->toBe(AccessFixtures::version('CE'))
        ->and($ce['role']['noHealthData'])->toBeTrue()
        ->and($ce['role']['isFixed'])->toBeFalse()
        ->and($ce['write'])->toBe(['stepUp' => true])
        ->and($rows['foundation.audit.read']['outsideCeiling'])->toBeTrue()
        ->and($rows['foundation.audit.read']['touchesHealthData'])->toBeTrue()
        ->and($rows['admin.web_pages.edit']['granted'])->toBeTrue()
        ->and($rows['web.sign_in.admin']['protected'])->toBeTrue()
        ->and($rows['foundation.backups.read_status']['protected'])->toBeFalse()
        ->and($rows['foundation.backups.read_status']['outsideCeiling'])->toBeFalse()
        ->and($rows['foundation.audit.read']['label']['en'])->toBeString()->not->toBe('')->not->toBe('permissions.foundation.audit.read')
        ->and($rows['foundation.audit.read']['label']['bn'])->not->toBe($rows['foundation.audit.read']['label']['en'])
        ->and($ce['actions']['savePermissions'])->toBe(url('/admin/roles/'.AccessFixtures::role('CE')->id.'/permissions'))
        ->and($ce['actions']['delete'])->toBeNull()
        ->and($adm['role']['isFixed'])->toBeTrue()
        ->and($adm['actions']['savePermissions'])->toBeNull();
});
