<?php

declare(strict_types=1);

use App\Modules\Foundation\Actions\SetStaffRoles;
use App\Modules\Foundation\Support\TwoStepRoles;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\SettingsFixtures;

/*
 * WP-09 verifier round 2, finding R2-L1: the staff page (AD-08) of a partner account offered the staff roles, and a save
 * answered 500 (the database trigger user_roles_kind_guard refused the grant; nothing was written). Plan decision 37:
 * "Only unscoped staff-kind roles here"; partner users and their roles come in WP-22. SetStaffRoles now refuses a target
 * account that is not of kind staff with 403 role_managed_by_partners, before any lock or write, and the page closes
 * the roles action of a partner account (no role options) and says why. A staff account is unchanged.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = AccessFixtures::actor(['ADM']);
    $this->partner = AccessFixtures::staff(['PU'], 'Lab Desk', 'partner');
    $this->staff = AccessFixtures::staff(['OPS'], 'Operations Staff');
});

/** @return array<string, mixed> the props of the staff page, as the browser gets them */
function partnerRolesProps(mixed $test, string $userId): array
{
    $response = $test->withHeaders(SettingsFixtures::inertia())->get("/admin/staff/{$userId}");
    $response->assertOk();
    expect($response->json('component'))->toBe('admin/staff/show');
    $test->flushHeaders();

    return $response->json('props');
}

it('refuses roles on a partner account by the route with 403 role_managed_by_partners, and writes nothing', function (array $codes): void {
    $before = app(TwoStepRoles::class)->activeCodes($this->partner->id);
    $grants = DB::table('user_roles')->where('user_id', $this->partner->id)->count();

    $json = $this->putJson("/admin/staff/{$this->partner->id}/roles", [
        'roles' => $codes, 'rolesVersion' => AccessFixtures::rolesVersion($this->partner), 'reason' => 'Lab desk helps operations',
    ]);
    $inertia = $this->withHeaders(SettingsFixtures::inertia(url("/admin/staff/{$this->partner->id}")))->put("/admin/staff/{$this->partner->id}/roles", [
        'roles' => $codes, 'rolesVersion' => AccessFixtures::rolesVersion($this->partner), 'reason' => 'Lab desk helps operations',
    ]);

    $json->assertForbidden()->assertJsonPath('code', 'role_managed_by_partners');
    $inertia->assertStatus(303)->assertSessionHasErrors('roles');
    expect(app(TwoStepRoles::class)->activeCodes($this->partner->id))->toBe($before)
        ->and(DB::table('user_roles')->where('user_id', $this->partner->id)->count())->toBe($grants)
        ->and(AccessFixtures::audits('staff.roles_changed'))->toHaveCount(0);
})->with([
    'a staff role' => [['OPS']],
    'no role' => [[]],
]);

it('refuses a partner account at the Action before any lock or write', function (): void {
    DB::enableQueryLog();
    $problem = AccessFixtures::problem(fn () => app(SetStaffRoles::class)->handle($this->admin, $this->partner, ['OPS'],
        AccessFixtures::rolesVersion($this->partner), 'Lab desk helps operations'));
    $writes = array_values(array_filter(array_column(DB::getQueryLog(), 'query'),
        fn (string $sql): bool => preg_match('/^\s*(update|insert|delete)\b|for\s+(no\s+key\s+)?update/i', $sql) === 1));
    DB::disableQueryLog();

    expect($problem)->toBe('role_managed_by_partners')
        ->and($writes)->toBe([])
        ->and(AccessFixtures::audits('staff.roles_changed'))->toHaveCount(0);
});

it('closes the roles action on the page of a partner account, with no role options and the reason why', function (): void {
    $props = partnerRolesProps($this, $this->partner->id);

    expect($props['actions']['setRoles'])->toBeNull()
        ->and($props['roleOptions'])->toBe([])
        ->and($props['roles']['closedReason'] ?? null)->toBe('partner_account')
        ->and($props['actions']['changePhone'])->toBe(url("/admin/staff/{$this->partner->id}/phone"));
});

it('has the words of the new refusal and of the page line in both languages', function (): void {
    foreach (['admin_access.problem.role_managed_by_partners', 'admin_staff.roles.partner_note'] as $key) {
        expect(trans($key, [], 'en'))->not->toBe($key)
            ->and(trans($key, [], 'bn'))->not->toBe($key)
            ->and(trans($key, [], 'bn'))->not->toBe(trans($key, [], 'en'));
    }
});

it('keeps a staff account as it was: the roles action open, the role options, the same roles props, a save works', function (): void {
    $props = partnerRolesProps($this, $this->staff->id);

    expect($props['actions']['setRoles'])->toBe(url("/admin/staff/{$this->staff->id}/roles"))
        ->and(array_column($props['roleOptions'], 'code'))->toContain('ADM', 'OPS', 'FIN')
        ->and($props['roles'])->toBe(['codes' => ['OPS'], 'rolesVersion' => AccessFixtures::rolesVersion($this->staff)]);

    $this->putJson("/admin/staff/{$this->staff->id}/roles", [
        'roles' => ['FIN'], 'rolesVersion' => AccessFixtures::rolesVersion($this->staff), 'reason' => 'Moves to finance',
    ])->assertStatus(303);
    expect(app(TwoStepRoles::class)->activeCodes($this->staff->id))->toBe(['FIN'])
        ->and(AccessFixtures::audits('staff.roles_changed'))->toHaveCount(1);
});
