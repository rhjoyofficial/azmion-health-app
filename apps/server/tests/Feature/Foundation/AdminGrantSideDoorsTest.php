<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Models\User;
use App\Modules\Foundation\Actions\DecideStaffApproval;
use App\Modules\Foundation\Actions\InviteStaff;
use App\Modules\Foundation\Actions\SetPin;
use App\Modules\Foundation\Actions\UpdateRolePermissions;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Models\StaffApproval;
use App\Modules\Foundation\Support\StaffEnrolment;
use App\Modules\Foundation\Support\TwoStepRoles;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;

/*
 * The side doors around the owner's decision B (21 Dec 2026: an ADM grant waits for a second admin whenever another
 * usable admin exists). Each door is proven shut:
 * (a) the role permission editor (ADM ticks keys on a role) never adds foundation.roles.manage to a role other than
 *     ADM: ProtectedPermissions freezes that key both ways on every role (422 protected_permission, decision 31), ADM
 *     itself is not editable (role_not_editable) and is never copied (role_not_copyable, decision 32), so no second
 *     road to admin power opens around the roles save;
 * (b) the invite never gives ADM or a role holding foundation.roles.manage (422 role_needs_enrolment, decision 36);
 * (c) the puppet path of verifier round 2, P2, end to end: A invites P on a number A holds, P sets its first PIN, A asks
 *     ADM for P: only a pending request, P holds no ADM, and P can approve nothing (neither A's other request nor its
 *     own grant).
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = AccessFixtures::staff(['ADM'], 'First Admin');
    $this->second = AccessFixtures::staff(['ADM'], 'Second Admin');
    AccessFixtures::signIn($this->admin);
});

/** @return list<string> the active role codes of $user, sorted */
function adminGrantSideDoorCodes(User $user): array
{
    $codes = app(TwoStepRoles::class)->activeCodes($user->id);
    sort($codes);

    return $codes;
}

function adminGrantSideDoorPhone(string $userId): ?string
{
    return User::query()->findOrFail($userId)->phone_enc;
}

/** @return list<string> the codes of every role that holds foundation.roles.manage */
function adminGrantSideDoorManagers(): array
{
    /** @var list<string> $codes */
    $codes = DB::table('role_permissions')->join('roles', 'roles.id', '=', 'role_permissions.role_id')
        ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
        ->where('permissions.key', 'foundation.roles.manage')->orderBy('roles.code')->pluck('roles.code')->all();

    return $codes;
}

it('(a) never lets the role editor add foundation.roles.manage to a role other than ADM: 422 protected_permission, by route and at the Action', function (): void {
    $roles = [AccessFixtures::role('OPS'), AccessFixtures::role('FIN'), AccessFixtures::customRole('OPS', 'OPSX')];

    foreach ($roles as $role) {
        $before = AccessFixtures::keys($role);
        $this->putJson("/admin/roles/{$role->id}/permissions", [
            'add' => ['foundation.roles.manage'], 'remove' => [], 'version' => AccessFixtures::version($role), 'reason' => 'A second admin',
        ])->assertStatus(422)->assertJsonPath('code', 'protected_permission');
        $atAction = AccessFixtures::problem(fn () => app(UpdateRolePermissions::class)->handle($this->admin, Role::query()->findOrFail($role->id),
            ['foundation.roles.manage'], [], AccessFixtures::version($role), 'A second admin'));

        expect($atAction)->toBe('protected_permission')
            ->and(AccessFixtures::keys($role))->toBe($before);
    }
    expect(adminGrantSideDoorManagers())->toBe(['ADM'])
        ->and(AccessFixtures::audits('role.permissions_changed'))->toHaveCount(0);
});

it('(a) keeps ADM itself out of the editor and never copies it into a custom role', function (): void {
    $adm = AccessFixtures::role('ADM');

    $this->putJson("/admin/roles/{$adm->id}/permissions", [
        'add' => ['settings.edit'], 'remove' => [], 'version' => AccessFixtures::version($adm), 'reason' => 'More power',
    ])->assertStatus(422)->assertJsonPath('code', 'role_not_editable');
    $this->postJson('/admin/roles', [
        'sourceRoleId' => $adm->id, 'code' => 'ADMTWO', 'nameBn' => 'দ্বিতীয় অ্যাডমিন', 'nameEn' => 'Second admin', 'reason' => 'A copy of ADM',
    ])->assertStatus(422)->assertJsonPath('code', 'role_not_copyable');

    expect(Role::query()->where('code', 'ADMTWO')->exists())->toBeFalse()
        ->and(adminGrantSideDoorManagers())->toBe(['ADM']);
});

it('(b) never gives ADM or a role holding foundation.roles.manage at invite: 422 role_needs_enrolment, by route and at the Action', function (): void {
    $managing = AccessFixtures::customRole('OPS', 'OPSMGR');
    DB::table('role_permissions')->insert([
        'role_id' => $managing->id, 'permission_id' => DB::table('permissions')->where('key', 'foundation.roles.manage')->value('id'),
    ]);
    $users = User::query()->count();

    foreach ([['ADM'], ['OPS', 'ADM'], ['OPSMGR']] as $roles) {
        $this->postJson('/admin/staff', [
            'phone' => '01755500011', 'phoneAgain' => '01755500011', 'displayName' => 'Puppet Staff', 'title' => null,
            'email' => null, 'roles' => $roles, 'reason' => 'New hire',
        ])->assertStatus(422)->assertJsonPath('code', 'role_needs_enrolment');
        expect(AccessFixtures::problem(fn () => app(InviteStaff::class)->handle($this->admin, '01755500011', 'Puppet Staff', null, null, $roles, 'New hire')))
            ->toBe('role_needs_enrolment');
    }

    expect(User::query()->count())->toBe($users)
        ->and(AccessFixtures::texts('+8801755500011'))->toBe([]);
});

it('(c) closes the puppet path of P2: A invites P on a number A holds, P enrols, A asks ADM for P: a pending request, P holds no ADM and approves nothing', function (): void {
    // A invites P on a number A holds (a second SIM), with a staff role.
    $this->postJson('/admin/staff', [
        'phone' => '01755500011', 'phoneAgain' => '01755500011', 'displayName' => 'Puppet Staff', 'title' => null,
        'email' => null, 'roles' => ['OPS'], 'reason' => 'New hire',
    ])->assertStatus(303);
    $puppet = User::query()->where('account_kind', 'staff')
        ->where('phone_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, '+8801755500011')))->sole();
    // P sets its first PIN at the sign-in gate, inside the window A opened: P is enrolled.
    app(SetPin::class)->handle($puppet, FactorsFixtures::PIN, FactorsFixtures::PIN);
    expect(app(StaffEnrolment::class)->isEnrolled($puppet->id))->toBeTrue();

    // A gives P ADM: B is a usable admin, so the save only asks for B's approval.
    $this->putJson("/admin/staff/{$puppet->id}/roles", [
        'roles' => ['OPS', 'ADM'], 'rolesVersion' => AccessFixtures::rolesVersion($puppet), 'reason' => 'Second admin',
    ])->assertStatus(303);
    $grant = StaffApproval::query()->where('target_user_id', $puppet->id)->sole();
    expect($grant->status)->toBe('pending')
        ->and($grant->action)->toBe('staff_roles_admin_grant')
        ->and(adminGrantSideDoorCodes($puppet))->toBe(['OPS']);

    // A also asks a change of B's number: the request P would approve for A in P2.
    $this->postJson("/admin/staff/{$this->second->id}/phone", ['phone' => '01922222222', 'phoneAgain' => '01922222222', 'reason' => 'Lost SIM'])
        ->assertStatus(303);
    $phone = StaffApproval::query()->where('target_user_id', $this->second->id)->sole();
    $secondPhone = adminGrantSideDoorPhone($this->second->id);

    AccessFixtures::signIn($puppet);
    $this->postJson("/admin/staff-approvals/{$phone->id}/approve", ['phone' => '01922222222'])->assertForbidden();
    $this->postJson("/admin/staff-approvals/{$grant->id}/approve")->assertForbidden();
    $this->getJson('/admin/staff-approvals')->assertForbidden();
    expect(fn () => app(DecideStaffApproval::class)->approve(User::query()->findOrFail($puppet->id), StaffApproval::query()->findOrFail($phone->id), '01922222222'))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(DecideStaffApproval::class)->approve(User::query()->findOrFail($puppet->id), StaffApproval::query()->findOrFail($grant->id)))
        ->toThrow(AuthorizationException::class);

    expect(adminGrantSideDoorCodes($puppet))->toBe(['OPS'])
        ->and(StaffApproval::query()->findOrFail($grant->id)->status)->toBe('pending')
        ->and(StaffApproval::query()->findOrFail($phone->id)->status)->toBe('pending')
        ->and(adminGrantSideDoorPhone($this->second->id))->toBe($secondPhone)
        ->and(AccessFixtures::audits('staff_approval.approved'))->toHaveCount(0);
});
