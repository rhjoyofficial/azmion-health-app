<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Foundation\Actions\DecideStaffApproval;
use App\Modules\Foundation\Actions\SetStaffRoles;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Models\StaffApproval;
use App\Modules\Foundation\Support\TwoStepRoles;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AccessFixtures;
use Tests\Support\SettingsFixtures;

/*
 * The owner's decision B (Joy, 21 Dec 2026: "granting the admin role needs a second admin's approval whenever another
 * working admin exists; a company with only one admin still grants alone"). Verifier round 2, P2: one admin made a
 * second admin alone (decision 37 had no second approver for a grant), and that account then approved the first admin's
 * own request, so one person met the two-person rule.
 *
 * A roles save (SetStaffRoles, PUT /admin/staff/{user}/roles) that ADDS ADM, or a role holding foundation.roles.manage
 * (decision 36 treats those like ADM), does not run at once while another usable admin exists besides the actor
 * (ActiveAdmins: active, ADM, enrolled second step; the target never counts as that admin). It opens one pending
 * staff_approvals request (action staff_roles_admin_grant) for the WHOLE requested set: the codes stored, the expected
 * roles version bound in the payload hash, the reason, the expiry, one open request per account and action, a notice to
 * the other admins. Another active admin with foundation.roles.manage and a fresh step-up approves it on the Waiting
 * approvals page, and the saved set then runs through the same SetStaffRoles path (locks, last-admin guard, enrolment
 * rule; a role set changed since the request answers 409 approval_stale and changes nothing). A save that adds no
 * admin-power role, and a company with one usable admin, run at once as before.
 *
 * Admins A (requester, signed in) and B (approver); P a staff member (OPS) who gets ADM.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->requester = AccessFixtures::staff(['ADM'], 'First Admin');
    $this->approver = AccessFixtures::staff(['ADM'], 'Second Admin');
    $this->target = AccessFixtures::staff(['OPS'], 'Target Staff');
    AccessFixtures::signIn($this->requester);
});

function adminGrantFresh(User $user): User
{
    return User::query()->findOrFail($user->id);
}

/**
 * The roles save of $target as the signed-in admin, as the page sends it.
 *
 * @param  list<string>  $codes
 * @return TestResponse<Response>
 */
function adminGrantSave(mixed $test, User $target, array $codes, string $reason = 'Night shift lead'): TestResponse
{
    return $test->putJson("/admin/staff/{$target->id}/roles", [
        'roles' => $codes, 'rolesVersion' => AccessFixtures::rolesVersion($target), 'reason' => $reason,
    ]);
}

/** @return list<string> the active role codes of $user, sorted */
function adminGrantCodes(User $user): array
{
    $codes = app(TwoStepRoles::class)->activeCodes($user->id);
    sort($codes);

    return $codes;
}

function adminGrantOpen(): StaffApproval
{
    return StaffApproval::query()->where('status', 'pending')->sole();
}

function adminGrantStatus(StaffApproval $approval): string
{
    return StaffApproval::query()->findOrFail($approval->id)->status;
}

/** A custom staff role that holds foundation.roles.manage (written by SQL: the role editor never adds that key). */
function adminGrantManagingRole(string $code): Role
{
    $role = AccessFixtures::customRole('OPS', $code);
    DB::table('role_permissions')->insert([
        'role_id' => $role->id, 'permission_id' => DB::table('permissions')->where('key', 'foundation.roles.manage')->value('id'),
    ]);

    return $role;
}

/** @param  TestResponse<Response>  $response */
function adminGrantAssertToast(TestResponse $response, string $key): void
{
    $response->assertSessionHas('inertia.flash_data.toast.message', fn (mixed $message): bool => in_array($message, [trans($key, [], 'en'), trans($key, [], 'bn')], true));
}

/** @return array<string, mixed> the columns of an audit row */
function adminGrantAudit(object $row): array
{
    return (array) $row;
}

/** @return array<string, mixed> the after values of an audit row */
function adminGrantAfter(object $row): array
{
    $after = json_decode((string) (adminGrantAudit($row)['after'] ?? ''), true);

    return is_array($after) ? $after : [];
}

/**
 * The waitsForSecondAdmin flag of one role option of the staff page, or null when the option or the flag is missing.
 *
 * @param  array<string, mixed>  $props
 */
function adminGrantWaits(array $props, string $code): ?bool
{
    $options = is_array($props['roleOptions'] ?? null) ? $props['roleOptions'] : [];
    foreach ($options as $option) {
        if (is_array($option) && ($option['code'] ?? null) === $code) {
            return is_bool($option['waitsForSecondAdmin'] ?? null) ? $option['waitsForSecondAdmin'] : null;
        }
    }

    return null;
}

/** @return array<string, mixed> the props of an Inertia visit, after checking the component */
function adminGrantProps(mixed $test, string $url, string $component): array
{
    $response = $test->withHeaders(SettingsFixtures::inertia())->get($url);
    $response->assertOk();
    expect($response->json('component'))->toBe($component);
    $test->flushHeaders();

    return $response->json('props');
}

it('waits for a second admin when a roles save adds ADM while another usable admin exists: one pending request for the whole set, nothing changes', function (): void {
    $response = adminGrantSave($this, $this->target, ['OPS', 'ADM']);

    $response->assertStatus(303);
    adminGrantAssertToast($response, 'admin_access.toast.approval_requested');
    $approval = adminGrantOpen();
    $requested = AccessFixtures::audits('staff_approval.requested');
    expect(adminGrantCodes($this->target))->toBe(['OPS'])
        ->and($approval->action)->toBe('staff_roles_admin_grant')
        ->and($approval->requested_by)->toBe($this->requester->id)
        ->and($approval->target_user_id)->toBe($this->target->id)
        ->and($approval->role_codes)->toBe(['ADM', 'OPS'])
        ->and($approval->new_phone_enc)->toBeNull()
        ->and($approval->reason)->toBe('Night shift lead')
        ->and(strlen((string) $approval->payload_hash))->toBe(32)
        ->and($approval->expires_at->equalTo($this->clock->now()->addMinutes(60)))->toBeTrue()
        ->and(AccessFixtures::audits('staff.roles_changed'))->toHaveCount(0)
        ->and($requested)->toHaveCount(1)
        ->and(adminGrantAfter($requested[0]))->toMatchArray(['action' => 'staff_roles_admin_grant', 'role_codes' => ['ADM', 'OPS']])
        ->and(AccessFixtures::notices($this->approver, 'security.admin_grant_requested'))->toBe(1)
        ->and(AccessFixtures::notices($this->requester, 'security.admin_grant_requested'))->toBe(0)
        ->and(AccessFixtures::notices($this->approver, 'security.admin_role_granted'))->toBe(0);
});

it('opens the request at the Action too: SetStaffRoles returns the pending request and grants nothing', function (): void {
    $result = app(SetStaffRoles::class)->handle($this->requester, adminGrantFresh($this->target), ['ADM', 'OPS'],
        AccessFixtures::rolesVersion($this->target), 'Night shift lead');

    expect($result)->toBeInstanceOf(StaffApproval::class)
        ->and($result?->id)->toBe(adminGrantOpen()->id)
        ->and(adminGrantCodes($this->target))->toBe(['OPS'])
        ->and(DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('user_roles.user_id', $this->target->id)->where('roles.code', 'ADM')->count())->toBe(0);
});

it('waits the same way for a role that holds foundation.roles.manage', function (): void {
    adminGrantManagingRole('OPSMGR');

    adminGrantSave($this, $this->target, ['OPSMGR'])->assertStatus(303);

    $approval = adminGrantOpen();
    expect($approval->action)->toBe('staff_roles_admin_grant')
        ->and($approval->role_codes)->toBe(['OPSMGR'])
        ->and(adminGrantCodes($this->target))->toBe(['OPS']);
});

it('runs a save that adds no admin-power role at once, as before, and a save that only takes ADM away too (decision 37 unchanged)', function (): void {
    $response = adminGrantSave($this, $this->target, ['FIN']);

    $response->assertStatus(303);
    adminGrantAssertToast($response, 'admin_access.toast.roles_saved');
    $third = AccessFixtures::staff(['ADM', 'OPS'], 'Third Admin');
    adminGrantSave($this, $third, ['OPS'])->assertStatus(303);

    expect(adminGrantCodes($this->target))->toBe(['FIN'])
        ->and(adminGrantCodes($third))->toBe(['OPS'])
        ->and(StaffApproval::query()->count())->toBe(0)
        ->and(AccessFixtures::audits('staff.roles_changed'))->toHaveCount(2);
});

it('lets a company with one usable admin grant alone: step-up, enrolment, a notice to every admin, the audit row', function (): void {
    // B can no longer sign in (its second step is open again), so A is the only usable admin.
    AccessFixtures::notEnrolled($this->approver, $this->requester);

    $response = adminGrantSave($this, $this->target, ['OPS', 'ADM']);

    $response->assertStatus(303);
    adminGrantAssertToast($response, 'admin_access.toast.roles_saved');
    expect(adminGrantCodes($this->target))->toBe(['ADM', 'OPS'])
        ->and(StaffApproval::query()->count())->toBe(0)
        ->and(AccessFixtures::audits('staff.roles_changed'))->toHaveCount(1)
        ->and(AccessFixtures::notices($this->requester, 'security.admin_role_granted'))->toBe(1);
});

it('never counts the target as the second admin: an admin target given a role-managing role, with no other usable admin, runs at once', function (): void {
    AccessFixtures::notEnrolled($this->approver, $this->requester);
    $adminTarget = AccessFixtures::staff(['ADM'], 'Target Admin');
    adminGrantManagingRole('OPSMGR');

    adminGrantSave($this, $adminTarget, ['ADM', 'OPSMGR'])->assertStatus(303);

    expect(adminGrantCodes($adminTarget))->toBe(['ADM', 'OPSMGR'])
        ->and(StaffApproval::query()->count())->toBe(0);
});

it('runs the saved set when another admin approves it from their own session with a fresh step-up', function (): void {
    adminGrantSave($this, $this->target, ['OPS', 'ADM'])->assertStatus(303);
    $approval = adminGrantOpen();
    AccessFixtures::signIn($this->approver);

    $response = $this->postJson("/admin/staff-approvals/{$approval->id}/approve");

    $response->assertStatus(303);
    adminGrantAssertToast($response, 'admin_access.toast.approval_approved');
    $decided = StaffApproval::query()->findOrFail($approval->id);
    $changed = AccessFixtures::audits('staff.roles_changed');
    expect(adminGrantCodes($this->target))->toBe(['ADM', 'OPS'])
        ->and($decided->status)->toBe('approved')
        ->and($decided->decided_by)->toBe($this->approver->id)
        ->and($changed)->toHaveCount(1)
        ->and(adminGrantAudit($changed[0])['subject_id'] ?? null)->toBe($this->target->id)
        ->and(adminGrantAudit($changed[0])['reason'] ?? null)->toBe('Night shift lead')
        ->and(adminGrantAfter($changed[0]))->toMatchArray(['added' => ['ADM'], 'removed' => []])
        ->and(AccessFixtures::audits('staff_approval.approved'))->toHaveCount(1)
        ->and(AccessFixtures::notices($this->approver, 'security.admin_role_granted'))->toBe(1)
        ->and(DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_roles.user_id', $this->target->id)
            ->where('roles.code', 'ADM')->whereNull('user_roles.revoked_at')->value('user_roles.granted_by'))->toBe($this->requester->id);
});

it('lets only another admin with a fresh step-up approve: never the requester, never the target', function (): void {
    adminGrantSave($this, $this->target, ['OPS', 'ADM'])->assertStatus(303);
    $approval = adminGrantOpen();
    $url = "/admin/staff-approvals/{$approval->id}/approve";

    $this->postJson($url)->assertForbidden()->assertJsonPath('code', 'cannot_approve_own_request');
    AccessFixtures::signIn($this->approver, stepUp: false);
    $this->postJson($url)->assertForbidden()->assertJsonPath('code', 'step_up_required');
    AccessFixtures::signIn($this->target);
    expect(fn () => app(DecideStaffApproval::class)->approve(adminGrantFresh($this->target), StaffApproval::query()->findOrFail($approval->id)))
        ->toThrow(AuthorizationException::class);

    expect(adminGrantCodes($this->target))->toBe(['OPS'])
        ->and(adminGrantStatus($approval))->toBe('pending')
        ->and(AccessFixtures::audits('staff.roles_changed'))->toHaveCount(0);
});

it('answers approval_stale and changes nothing when the role set changed after the request', function (): void {
    adminGrantSave($this, $this->target, ['OPS', 'ADM'])->assertStatus(303);
    $approval = adminGrantOpen();
    // A save that adds no admin-power role runs at once and moves the roles version.
    adminGrantSave($this, $this->target, ['OPS', 'FIN'])->assertStatus(303);
    AccessFixtures::signIn($this->approver);

    $this->postJson("/admin/staff-approvals/{$approval->id}/approve")->assertStatus(409)->assertJsonPath('code', 'approval_stale');
    $atAction = AccessFixtures::problem(fn () => app(DecideStaffApproval::class)->approve(adminGrantFresh($this->approver), StaffApproval::query()->findOrFail($approval->id)));

    expect($atAction)->toBe('approval_stale')
        ->and(adminGrantCodes($this->target))->toBe(['FIN', 'OPS'])
        ->and(adminGrantStatus($approval))->toBe('pending')
        ->and(AccessFixtures::audits('staff.roles_changed'))->toHaveCount(1)
        ->and(AccessFixtures::audits('staff_approval.approved'))->toHaveCount(0);
});

it('keeps the enrolment rule: refused at the request, and at the approval when the second step was reset meanwhile', function (): void {
    AccessFixtures::notEnrolled($this->target, $this->requester);
    adminGrantSave($this, $this->target, ['OPS', 'ADM'])->assertStatus(422)->assertJsonPath('code', 'second_step_not_enrolled');
    expect(StaffApproval::query()->count())->toBe(0);

    $other = AccessFixtures::staff(['OPS'], 'Other Staff');
    adminGrantSave($this, $other, ['OPS', 'ADM'])->assertStatus(303);
    $approval = adminGrantOpen();
    AccessFixtures::notEnrolled($other, $this->requester);
    AccessFixtures::signIn($this->approver);

    $this->postJson("/admin/staff-approvals/{$approval->id}/approve")->assertStatus(422)->assertJsonPath('code', 'second_step_not_enrolled');

    expect(adminGrantCodes($other))->toBe(['OPS'])
        ->and(adminGrantStatus($approval))->toBe('pending');
});

it('keeps the last-admin guard on the approval path: a set that also takes ADM from the last usable admin answers last_admin', function (): void {
    $adminTarget = AccessFixtures::staff(['ADM'], 'Target Admin');
    adminGrantManagingRole('OPSMGR');
    // Adds OPSMGR (admin power) and takes ADM away; B is usable, so it waits.
    adminGrantSave($this, $adminTarget, ['OPSMGR'])->assertStatus(303);
    $approval = adminGrantOpen();
    // Then A and B can no longer sign in: the target is the last usable admin.
    AccessFixtures::notEnrolled($this->requester, $this->approver);
    AccessFixtures::notEnrolled($this->approver, $this->requester);
    AccessFixtures::signIn($this->approver);

    $problem = AccessFixtures::problem(fn () => app(DecideStaffApproval::class)->approve(adminGrantFresh($this->approver), StaffApproval::query()->findOrFail($approval->id)));

    expect($problem)->toBe('last_admin')
        ->and(adminGrantCodes($adminTarget))->toBe(['ADM'])
        ->and(adminGrantStatus($approval))->toBe('pending');
});

it('refuses, cancels, keeps one open request per account and expires as the other requests do', function (): void {
    adminGrantSave($this, $this->target, ['OPS', 'ADM'])->assertStatus(303);
    adminGrantSave($this, $this->target, ['ADM'])->assertStatus(409)->assertJsonPath('code', 'approval_pending');
    $refused = adminGrantOpen();
    AccessFixtures::signIn($this->approver);
    $this->postJson("/admin/staff-approvals/{$refused->id}/refuse")->assertStatus(303);
    expect(adminGrantStatus($refused))->toBe('refused')
        ->and(AccessFixtures::notices($this->requester, 'security.staff_approval_refused'))->toBe(1);

    AccessFixtures::signIn($this->requester);
    adminGrantSave($this, $this->target, ['OPS', 'ADM'])->assertStatus(303);
    $cancelled = adminGrantOpen();
    $this->postJson("/admin/staff-approvals/{$cancelled->id}/cancel")->assertStatus(303);
    expect(adminGrantStatus($cancelled))->toBe('cancelled');

    adminGrantSave($this, $this->target, ['OPS', 'ADM'])->assertStatus(303);
    $expired = adminGrantOpen();
    $this->clock->advance('61 minutes');
    AccessFixtures::signIn($this->approver);
    $this->postJson("/admin/staff-approvals/{$expired->id}/approve")->assertStatus(409)->assertJsonPath('code', 'approval_expired');

    expect(adminGrantStatus($expired))->toBe('expired')
        ->and(adminGrantCodes($this->target))->toBe(['OPS'])
        ->and(AccessFixtures::audits('staff.roles_changed'))->toHaveCount(0);
});

it('shows the role codes asked for on the Waiting approvals page and on the account, and which role options wait', function (): void {
    $before = adminGrantProps($this, "/admin/staff/{$this->target->id}", 'admin/staff/show');
    adminGrantSave($this, $this->target, ['OPS', 'ADM'])->assertStatus(303);
    $approval = adminGrantOpen();
    AccessFixtures::signIn($this->approver);

    $rows = adminGrantProps($this, '/admin/staff-approvals', 'admin/staff/approvals')['approvals']['data'];
    $show = adminGrantProps($this, "/admin/staff/{$this->target->id}", 'admin/staff/show');

    expect(adminGrantWaits($before, 'ADM'))->toBeTrue()
        ->and(adminGrantWaits($before, 'OPS'))->toBeFalse()
        ->and($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['approvalId' => $approval->id, 'action' => 'staff_roles_admin_grant', 'roleCodes' => ['ADM', 'OPS'],
            'newPhoneMasked' => null, 'approveUrl' => url("/admin/staff-approvals/{$approval->id}/approve")])
        ->and(array_column(is_array($show['approvals'] ?? null) ? $show['approvals'] : [], 'roleCodes'))->toBe([['ADM', 'OPS']]);

    // With A unable to sign in, B is the only usable admin: giving ADM no longer waits.
    AccessFixtures::notEnrolled($this->requester, $this->approver);
    $alone = adminGrantProps($this, "/admin/staff/{$this->target->id}", 'admin/staff/show');
    expect(adminGrantWaits($alone, 'ADM'))->toBeFalse();
});
