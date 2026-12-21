<?php

declare(strict_types=1);

use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Foundation\Models\StaffApproval;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\TwoStepRoles;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AccessFixtures;
use Tests\Support\FlowsFixtures;

/*
 * Item 8 of the owner's decision B (lead's rule after an automated security review, 21 Dec 2026). The sole-admin
 * exception of decision B ("no other usable admin: the admin grants alone") rests on a count the admin can lower alone:
 * admin A locks admin R (a lock needs no second admin), or takes R's ADM away (a removal needs no approval), so A is the
 * only usable admin; A gives ADM to a puppet alone, then unlocks R or gives ADM back, which the puppet now approves.
 *
 * The rule: when no other usable admin exists, a roles save that adds ADM, or a role holding foundation.roles.manage, is
 * refused with 409 admin_grant_cooling (nothing written) if the SAME admin, within the last
 * auth.admin_grant_cooldown_hours hours (default 72, 24 to 720), locked an account that held ADM at the time, or removed
 * ADM from any account. The facts come from the audit trail, which no one can edit (audit_logs is append-only): the
 * account.locked row (actor, account, time) with the account's ADM grant not ended before it, and the user_role.revoked
 * row of an ADM grant (actor, grant, time). Outside the window the sole admin grants alone as before; with another
 * usable admin the approval path of decision B is unchanged.
 *
 * Admins A (signed in) and R; T a staff member (OPS) who gets ADM.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = AccessFixtures::staff(['ADM'], 'First Admin');
    $this->other = AccessFixtures::staff(['ADM'], 'Other Admin');
    $this->target = AccessFixtures::staff(['OPS'], 'Target Staff');
    AccessFixtures::signIn($this->admin);
});

/**
 * The roles save of $target as the signed-in admin, as the page sends it.
 *
 * @param  list<string>  $codes
 * @return TestResponse<Response>
 */
function adminCoolingSave(mixed $test, User $target, array $codes): TestResponse
{
    return $test->putJson("/admin/staff/{$target->id}/roles", [
        'roles' => $codes, 'rolesVersion' => AccessFixtures::rolesVersion($target), 'reason' => 'Night shift lead',
    ]);
}

/** @return TestResponse<Response> the lock of $account by the signed-in admin, through the staff page route */
function adminCoolingLock(mixed $test, User $account): TestResponse
{
    return $test->postJson("/admin/staff/{$account->id}/lock", ['reason' => 'Left the company']);
}

/** @return list<string> the active role codes of $user, sorted */
function adminCoolingCodes(User $user): array
{
    $codes = app(TwoStepRoles::class)->activeCodes($user->id);
    sort($codes);

    return $codes;
}

/** Nothing of a grant was written for $target: no ADM, no request, no grant audit. */
function adminCoolingNothingGranted(User $target): void
{
    expect(adminCoolingCodes($target))->toBe(['OPS'])
        ->and(StaffApproval::query()->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'staff.roles_changed')->where('subject_id', $target->id)->count())->toBe(0);
}

it('refuses the sole admin\'s ADM grant with 409 admin_grant_cooling after that admin locked an admin, and grants nothing', function (): void {
    adminCoolingLock($this, $this->other)->assertStatus(303);
    expect(DB::table('users')->where('id', $this->other->id)->value('status'))->toBe('locked');

    adminCoolingSave($this, $this->target, ['OPS', 'ADM'])->assertStatus(409)->assertJsonPath('code', 'admin_grant_cooling');
    adminCoolingNothingGranted($this->target);
});

it('refuses the same after the lock through the app API (the audit row carries the token\'s admin)', function (): void {
    // The app route takes a real token only: drop the browser sign-in of beforeEach for this call (EnsureTokenFresh).
    app('auth')->forgetGuards();
    [$token] = FlowsFixtures::appToken($this->admin, Surface::DoctorApp);
    $this->postJson("/api/v1/admin/users/{$this->other->id}/lock", ['reason' => 'Abuse report'], ['Authorization' => "Bearer {$token}"])
        ->assertOk();
    AccessFixtures::signIn($this->admin);

    adminCoolingSave($this, $this->target, ['OPS', 'ADM'])->assertStatus(409)->assertJsonPath('code', 'admin_grant_cooling');
    adminCoolingNothingGranted($this->target);
});

it('refuses the sole admin\'s grant after that admin took ADM away from another admin, also for a role holding foundation.roles.manage', function (): void {
    adminCoolingSave($this, $this->other, ['OPS'])->assertStatus(303);
    expect(adminCoolingCodes($this->other))->toBe(['OPS']);

    adminCoolingSave($this, $this->target, ['OPS', 'ADM'])->assertStatus(409)->assertJsonPath('code', 'admin_grant_cooling');
    adminCoolingNothingGranted($this->target);

    $managing = AccessFixtures::customRole('OPS', 'OPSMGR');
    DB::table('role_permissions')->insert([
        'role_id' => $managing->id,
        'permission_id' => DB::table('permissions')->where('key', 'foundation.roles.manage')->value('id'),
    ]);
    adminCoolingSave($this, $this->target, ['OPS', 'OPSMGR'])->assertStatus(409)->assertJsonPath('code', 'admin_grant_cooling');
    adminCoolingNothingGranted($this->target);
});

it('lets the sole admin grant alone once auth.admin_grant_cooldown_hours have passed (default 72), not before', function (): void {
    adminCoolingLock($this, $this->other)->assertStatus(303);

    $this->clock->advance('71 hours');
    AccessFixtures::signIn($this->admin);
    adminCoolingSave($this, $this->target, ['OPS', 'ADM'])->assertStatus(409)->assertJsonPath('code', 'admin_grant_cooling');

    $this->clock->advance('2 hours');
    AccessFixtures::signIn($this->admin);
    adminCoolingSave($this, $this->target, ['OPS', 'ADM'])->assertStatus(303);
    expect(adminCoolingCodes($this->target))->toBe(['ADM', 'OPS'])
        ->and(StaffApproval::query()->count())->toBe(0);
});

it('reads the window from the setting auth.admin_grant_cooldown_hours', function (): void {
    app(SettingsService::class)->asSystem()->set('auth.admin_grant_cooldown_hours', 24, SettingScope::global(), 'Shorter window');
    AccessFixtures::signIn($this->admin);
    adminCoolingSave($this, $this->other, ['OPS'])->assertStatus(303);

    $this->clock->advance('25 hours');
    AccessFixtures::signIn($this->admin);
    adminCoolingSave($this, $this->target, ['OPS', 'ADM'])->assertStatus(303);
    expect(adminCoolingCodes($this->target))->toBe(['ADM', 'OPS']);
});

it('is not blocked by another admin\'s lock or removal, nor by locking an account that held no ADM', function (): void {
    $third = AccessFixtures::staff(['ADM'], 'Third Admin');
    $plain = AccessFixtures::staff(['FIN'], 'Plain Staff');

    // The third admin locks the other admin and takes nothing else; then the third admin's second step is reset by
    // the fixture (not by A), so A is the only usable admin and has lowered nothing.
    AccessFixtures::signIn($third);
    adminCoolingLock($this, $this->other)->assertStatus(303);
    AccessFixtures::notEnrolled($third, $third);

    // A locks a staff member who never held ADM and removes a role that is not ADM.
    AccessFixtures::signIn($this->admin);
    adminCoolingLock($this, $plain)->assertStatus(303);
    adminCoolingSave($this, $this->target, [])->assertStatus(303);
    adminCoolingSave($this, $this->target, ['OPS'])->assertStatus(303);

    adminCoolingSave($this, $this->target, ['OPS', 'ADM'])->assertStatus(303);
    expect(adminCoolingCodes($this->target))->toBe(['ADM', 'OPS'])
        ->and(StaffApproval::query()->count())->toBe(0);
});

it('keeps the approval path of decision B when another usable admin exists, even after the admin locked one', function (): void {
    $third = AccessFixtures::staff(['ADM'], 'Third Admin');
    adminCoolingLock($this, $third)->assertStatus(303);

    adminCoolingSave($this, $this->target, ['OPS', 'ADM'])->assertStatus(303);
    expect(adminCoolingCodes($this->target))->toBe(['OPS'])
        ->and(StaffApproval::query()->where('status', 'pending')->value('action'))->toBe('staff_roles_admin_grant');
});

it('has the setting auth.admin_grant_cooldown_hours: whole hours, 72 by default, 24 to 720, step-up class role, no spec row', function (): void {
    /** @var list<array<string, mixed>> $rows */
    $rows = require base_path('database/data/settings-catalogue.php');
    $row = collect($rows)->firstWhere('key', 'auth.admin_grant_cooldown_hours');

    expect($row)->toBeArray()
        ->and($row)->toMatchArray([
            'spec_row' => null, 'type' => 'int', 'default' => 72, 'min' => 24, 'max' => 720, 'allowed' => null,
            'scopes' => ['global'], 'who' => 'settings.edit', 'effect' => 'now',
            'sensitive' => false, 'step_up' => true, 'step_up_class' => 'role',
        ])
        ->and(app(SettingsService::class)->int('auth.admin_grant_cooldown_hours'))->toBe(72);

    $set = fn (int $hours) => app(SettingsService::class)->asSystem()->set('auth.admin_grant_cooldown_hours', $hours, SettingScope::global(), 'Bounds');
    expect(fn () => $set(23))->toThrow(InvalidSettingValue::class)
        ->and(fn () => $set(721))->toThrow(InvalidSettingValue::class);
    $set(24);
    expect(app(SettingsService::class)->int('auth.admin_grant_cooldown_hours'))->toBe(24);
    $set(720);
    expect(app(SettingsService::class)->int('auth.admin_grant_cooldown_hours'))->toBe(720);
});

it('has the words of the problem and of the setting in both languages', function (): void {
    foreach ([
        'admin_access.problem.admin_grant_cooling',
        'settings_catalogue.auth.admin_grant_cooldown_hours.label',
        'settings_catalogue.auth.admin_grant_cooldown_hours.description',
    ] as $key) {
        $en = trans($key, [], 'en');
        $bn = trans($key, [], 'bn');
        expect($en)->not->toBe($key)
            ->and($bn)->not->toBe($key)
            ->and($bn)->not->toBe($en);
    }
});
