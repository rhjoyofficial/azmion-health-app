<?php

declare(strict_types=1);

use App\Modules\Foundation\Actions\UpdateRolePermissions;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Support\ProtectedPermissions;
use Tests\Support\AccessFixtures;

/*
 * Protected keys per role (plan-WP-09 decision 31): 422 `protected_permission`, nothing written.
 * (a) the four sign-in keys, foundation.roles.manage and foundation.retention.release are frozen both ways (never removed, never added) on system roles,
 *     and a custom role keeps exactly the sign-in keys it was copied with;
 * (b) foundation.menus.read_own is never removed from any role;
 * (c) the patients' statutory rights: accounts.consent.manage_own and accounts.data_rights.request_own never removed from
 *     PAT, FAD or CG; accounts.ai_listening.withdraw never removed from PAT or FAD.
 * A refused key in a save refuses the whole save, a legitimate change in it included.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = AccessFixtures::actor(['ADM']);
});

/** The role of a case: a system role by code, or `copy:<code>` for a custom copy of it. */
function protectedPermsRole(string $role): Role
{
    return str_starts_with($role, 'copy:') ? AccessFixtures::customRole(substr($role, 5), 'CP'.substr($role, 5)) : AccessFixtures::role($role);
}

it('refuses every protected change and writes nothing, also beside a legitimate change', function (string $role, string $key, string $direction): void {
    $target = protectedPermsRole($role);
    $keys = AccessFixtures::keys($target);
    $version = AccessFixtures::version($target);
    // A key no case protects, changed in the same save the other way round from the case.
    $add = $direction === 'add' ? [$key] : ['foundation.backups.read_status'];
    $remove = $direction === 'remove' ? [$key] : [];
    expect(in_array($key, $keys, true))->toBe($direction === 'remove');

    $problem = AccessFixtures::problem(fn () => app(UpdateRolePermissions::class)
        ->handle($this->admin, $target, $add, $remove, $version, 'Protected key test'));

    expect($problem)->toBe('protected_permission')
        ->and(AccessFixtures::keys($target))->toBe($keys)
        ->and(AccessFixtures::version($target))->toBe($version)
        ->and(app(ProtectedPermissions::class)->refused($target, $add, $remove))->toBe($key);
})->with([
    'PAT loses its sign-in' => ['PAT', 'web.sign_in.patient', 'remove'],
    'DOC loses its app sign-in' => ['DOC', 'web.sign_in.doctor_app', 'remove'],
    'ML loses the console' => ['ML', 'web.sign_in.console', 'remove'],
    'OPS loses the admin panel' => ['OPS', 'web.sign_in.admin', 'remove'],
    'PAT gets the admin panel' => ['PAT', 'web.sign_in.admin', 'add'],
    'OPS gets the console' => ['OPS', 'web.sign_in.console', 'add'],
    'FIN gets the patient site' => ['FIN', 'web.sign_in.patient', 'add'],
    'CE gets the role editor' => ['CE', 'foundation.roles.manage', 'add'],
    'APR gets the role editor' => ['APR', 'foundation.roles.manage', 'add'],
    'a copy of OPS loses the admin panel' => ['copy:OPS', 'web.sign_in.admin', 'remove'],
    'a copy of OPS gets the console' => ['copy:OPS', 'web.sign_in.console', 'add'],
    'a copy of FIN gets the role editor' => ['copy:FIN', 'foundation.roles.manage', 'add'],
    'OPS gets the release of a stopped deletion' => ['OPS', 'foundation.retention.release', 'add'],
    'a copy of OPS gets the release of a stopped deletion' => ['copy:OPS', 'foundation.retention.release', 'add'],
    'OPS loses its own menus' => ['OPS', 'foundation.menus.read_own', 'remove'],
    'PAT loses its own menus' => ['PAT', 'foundation.menus.read_own', 'remove'],
    'a copy of CE loses its own menus' => ['copy:CE', 'foundation.menus.read_own', 'remove'],
    'PAT loses consent' => ['PAT', 'accounts.consent.manage_own', 'remove'],
    'FAD loses consent' => ['FAD', 'accounts.consent.manage_own', 'remove'],
    'CG loses consent' => ['CG', 'accounts.consent.manage_own', 'remove'],
    'PAT loses data rights' => ['PAT', 'accounts.data_rights.request_own', 'remove'],
    'FAD loses data rights' => ['FAD', 'accounts.data_rights.request_own', 'remove'],
    'CG loses data rights' => ['CG', 'accounts.data_rights.request_own', 'remove'],
    'PAT loses AI listening withdraw' => ['PAT', 'accounts.ai_listening.withdraw', 'remove'],
    'FAD loses AI listening withdraw' => ['FAD', 'accounts.ai_listening.withdraw', 'remove'],
]);

it('lets the same keys change where no rule protects them', function (string $role, array $add, array $remove): void {
    $target = AccessFixtures::role($role);

    $problem = AccessFixtures::problem(fn () => app(UpdateRolePermissions::class)
        ->handle($this->admin, $target, $add, $remove, AccessFixtures::version($target), 'Not protected'));

    expect($problem)->toBeNull()
        ->and(app(ProtectedPermissions::class)->refused($target, $add, $remove))->toBeNull()
        ->and(array_intersect($add, AccessFixtures::keys($target)))->toBe($add)
        ->and(array_intersect($remove, AccessFixtures::keys($target)))->toBe([]);
})->with([
    'OPS gives up consent (staff, not a statutory patient right)' => ['OPS', [], ['accounts.consent.manage_own']],
    'ML gives up data rights' => ['ML', [], ['accounts.data_rights.request_own']],
    'CG gets AI listening withdraw (adding is not protected)' => ['CG', ['accounts.ai_listening.withdraw'], []],
]);
