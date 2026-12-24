<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Foundation\Actions\UpdateRolePermissions;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Support\RoleCeiling;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;

/*
 * A tick never goes beyond the role's ceiling (plan-WP-09 decision 55, review R10): a key that touches health data may
 * be ADDED only when the matrix cell of that key for that role grants (A, O, S or R); for a custom role the cell of the
 * system role it goes back to counts (roles.based_on_role_id). Anything beyond is 422 `outside_role_ceiling`. A key that
 * does not touch health data may be added to any role (within the protected keys), also where the cell is N: the named
 * case of the two doctor approval keys (plan-WP-11 item 9.2). Removing is always allowed.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = AccessFixtures::actor(['ADM']);
});

function roleCeilingSave(User $actor, Role $role, array $add, array $remove = []): ?string
{
    return AccessFixtures::problem(fn () => app(UpdateRolePermissions::class)
        ->handle($actor, $role, $add, $remove, AccessFixtures::version($role), 'Ceiling test'));
}

it('refuses a health key whose matrix cell does not grant the role, and writes nothing', function (string $code): void {
    $role = AccessFixtures::role($code);
    $keys = AccessFixtures::keys($role);

    expect(roleCeilingSave($this->admin, $role, ['foundation.audit.read']))->toBe('outside_role_ceiling')
        ->and(AccessFixtures::keys($role))->toBe($keys);
})->with(['OPS', 'FIN', 'CE', 'HW', 'APR']);

it('adds a health key back inside the ceiling (OPS R on dependants)', function (): void {
    $ops = AccessFixtures::role('OPS');
    expect(roleCeilingSave($this->admin, $ops, [], ['accounts.dependants.manage']))->toBeNull()
        ->and(roleCeilingSave($this->admin, $ops, ['accounts.dependants.manage']))->toBeNull()
        ->and(AccessFixtures::keys($ops))->toContain('accounts.dependants.manage');
});

it('reads the ceiling of a custom role from the system role it goes back to', function (): void {
    $copyOfMl = AccessFixtures::customRole('ML', 'MLX');
    $copyOfOps = AccessFixtures::customRole('OPS', 'OPSX');
    // A copy of a copy goes back to the same system role.
    $copyOfCopy = AccessFixtures::customRole('OPSX', 'OPSY');
    DB::table('role_permissions')->where('role_id', $copyOfMl->id)
        ->where('permission_id', DB::table('permissions')->where('key', 'foundation.audit.read')->value('id'))->delete();

    expect($copyOfCopy->getAttribute('based_on_role_id'))->toBe(AccessFixtures::role('OPS')->id)
        ->and(roleCeilingSave($this->admin, $copyOfMl, ['foundation.audit.read']))->toBeNull()
        ->and(roleCeilingSave($this->admin, $copyOfOps, ['foundation.audit.read']))->toBe('outside_role_ceiling')
        ->and(roleCeilingSave($this->admin, $copyOfCopy, ['foundation.audit.read']))->toBe('outside_role_ceiling');
});

it('adds a key that touches no health data to any role, also where the cell is N', function (): void {
    $fin = AccessFixtures::role('FIN');

    expect(roleCeilingSave($this->admin, $fin, ['foundation.backups.read_status']))->toBeNull()
        ->and(AccessFixtures::keys($fin))->toContain('foundation.backups.read_status');
});

it('named case (plan-WP-11 9.2): the two doctor approval keys ticked on a copy of FIN and on a copy of OPS, which starts without them, and removed again', function (): void {
    $keys = ['doctors.applications.decide', 'doctors.credentials.approve'];
    expect(DB::table('permissions')->whereIn('key', $keys)->where('touches_health_data', false)->count())->toBe(2);

    $copyOfFin = AccessFixtures::customRole('FIN', 'FINX');
    $copyOfOps = AccessFixtures::customRole('OPS', 'OPSD');
    expect(array_intersect($keys, AccessFixtures::keys($copyOfFin)))->toBe([])
        ->and(array_intersect($keys, AccessFixtures::keys($copyOfOps)))->toBe([]);

    expect(roleCeilingSave($this->admin, $copyOfFin, $keys))->toBeNull()
        ->and(AccessFixtures::keys($copyOfFin))->toContain(...$keys)
        ->and(roleCeilingSave($this->admin, $copyOfOps, $keys))->toBeNull()
        ->and(AccessFixtures::keys($copyOfOps))->toContain(...$keys);

    expect(roleCeilingSave($this->admin, $copyOfOps, [], $keys))->toBeNull()
        ->and(array_intersect($keys, AccessFixtures::keys($copyOfOps)))->toBe([]);
});

it('always lets a health key be removed', function (): void {
    $ml = AccessFixtures::role('ML');

    expect(roleCeilingSave($this->admin, $ml, [], ['foundation.audit.read']))->toBeNull()
        ->and(AccessFixtures::keys($ml))->not->toContain('foundation.audit.read');
});

it('answers the ceiling per role and key in RoleCeiling (the page marks the same keys)', function (): void {
    $ceiling = app(RoleCeiling::class);

    expect($ceiling->allows(AccessFixtures::role('ML'), 'foundation.audit.read'))->toBeTrue()
        ->and($ceiling->allows(AccessFixtures::role('OPS'), 'foundation.audit.read'))->toBeFalse()
        ->and($ceiling->allows(AccessFixtures::role('CE'), 'foundation.audit.read'))->toBeFalse()
        ->and($ceiling->allows(AccessFixtures::role('FIN'), 'doctors.applications.decide'))->toBeTrue()
        ->and($ceiling->allows(AccessFixtures::customRole('ML', 'MLC'), 'foundation.audit.read'))->toBeTrue();
});
