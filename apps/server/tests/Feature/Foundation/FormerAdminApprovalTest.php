<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Models\User;
use App\Modules\Foundation\Actions\ChangeStaffPhone;
use App\Modules\Foundation\Actions\RequestStaffApproval;
use App\Modules\Foundation\Actions\ResetSecondStep;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\Models\StaffApproval;
use App\Modules\Foundation\Support\TwoStepRoles;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AccessFixtures;
use Tests\Support\SettingsFixtures;

/*
 * The owner's decision A (Joy, 21 Dec 2026: "follow your recommendation - A, ask approval if someone ever held admin").
 * The second path of verifier round 1 (part G) and round 2 (P1): one admin removes ADM from admin C (decision 37 needs
 * no second approver for roles), changes C's number at once because C is no admin any more, and gives ADM back after
 * the new holder of the number enrols. Decision A closes it: a phone change and a second step reset wait for a second
 * admin's approval when the target holds ADM now OR has ever held it (any user_roles row of role ADM, revoked or not),
 * whatever the account status. A staff member who never held ADM is unchanged: one admin with a fresh step-up changes
 * the number or resets the second step at once (decision 54).
 *
 * Admins A (requester, signed in), B (approver) and C (the target). C's ADM is removed through the real roles route,
 * as the verifier did; a device row of C written after that proves nothing was signed out.
 */

const FORMER_ADMIN_OLD = '+8801711111111';

const FORMER_ADMIN_NEW = '+8801922222222';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->requester = AccessFixtures::staff(['ADM'], 'First Admin');
    $this->approver = AccessFixtures::staff(['ADM'], 'Second Admin');
    $this->target = AccessFixtures::staff(['ADM'], 'Target Admin');
    $this->target->forceFill(['phone_enc' => FORMER_ADMIN_OLD, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, FORMER_ADMIN_OLD)])->save();
    AccessFixtures::signIn($this->requester);
});

function formerAdminFresh(User $user): User
{
    return User::query()->findOrFail($user->id);
}

/** Admin A takes ADM from $target through the roles route (decision 37: one admin, no second approver), leaving OPS. */
function formerAdminRemoveAdm(mixed $test, User $target): void
{
    $test->putJson("/admin/staff/{$target->id}/roles", [
        'roles' => ['OPS'], 'rolesVersion' => AccessFixtures::rolesVersion($target), 'reason' => 'Moves to operations',
    ])->assertStatus(303);
    expect(app(TwoStepRoles::class)->activeCodes($target->id))->toBe(['OPS'])
        ->and(DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('user_roles.user_id', $target->id)->where('roles.code', 'ADM')->whereNotNull('user_roles.revoked_at')->count())->toBe(1);
}

/** @return TestResponse<Response> */
function formerAdminAskPhone(mixed $test, User $target): TestResponse
{
    return $test->postJson("/admin/staff/{$target->id}/phone", ['phone' => '01922222222', 'phoneAgain' => '01922222222', 'reason' => 'Lost SIM']);
}

/** @return TestResponse<Response> */
function formerAdminAskReset(mixed $test, User $target): TestResponse
{
    return $test->postJson("/admin/staff/{$target->id}/reset-second-step", ['reason' => 'Lost phone']);
}

/**
 * The toast a staff write flashed (either language).
 *
 * @param  TestResponse<Response>  $response
 */
function formerAdminAssertToast(TestResponse $response, string $key): void
{
    $response->assertSessionHas('inertia.flash_data.toast.message', fn (mixed $message): bool => in_array($message, [trans($key, [], 'en'), trans($key, [], 'bn')], true));
}

/** @return array<string, mixed> the props of the staff page, as the browser gets them */
function formerAdminProps(mixed $test, User $target): array
{
    $response = $test->withHeaders(SettingsFixtures::inertia())->get("/admin/staff/{$target->id}");
    $response->assertOk();
    expect($response->json('component'))->toBe('admin/staff/show');
    $test->flushHeaders();

    return $response->json('props');
}

/** Nothing on the target changed: the number, the PIN, no enrolment window, the device still signed in, no change audited. */
function formerAdminUntouched(User $target, DeviceSession $device, string $pinHash): void
{
    $fresh = formerAdminFresh($target);
    expect($fresh->phone_enc)->toBe(FORMER_ADMIN_OLD)
        ->and($fresh->pin_hash)->toBe($pinHash)
        ->and(DB::table('user_two_factor')->where('user_id', $target->id)->value('enrol_until'))->toBeNull()
        ->and(DeviceSession::query()->findOrFail($device->id)->revoked_at)->toBeNull()
        ->and(AccessFixtures::audits('staff.phone_changed'))->toHaveCount(0)
        ->and(AccessFixtures::audits('two_factor.reset_by_admin'))->toHaveCount(0)
        ->and(AccessFixtures::texts(FORMER_ADMIN_NEW))->toBe([]);
}

function formerAdminDevice(User $target): DeviceSession
{
    return DeviceSession::factory()->create(['user_id' => $target->id, 'app' => 'web', 'platform' => 'web']);
}

it('closes the verifier path G: ADM removed from C, then a phone change of C only writes a pending request and changes nothing', function (): void {
    formerAdminRemoveAdm($this, $this->target);
    $device = formerAdminDevice($this->target);
    $pinHash = (string) formerAdminFresh($this->target)->pin_hash;

    $response = formerAdminAskPhone($this, $this->target);

    $response->assertStatus(303);
    formerAdminAssertToast($response, 'admin_access.toast.approval_requested');
    $approval = StaffApproval::query()->where('target_user_id', $this->target->id)->where('status', 'pending')->sole();
    expect($approval->action)->toBe(StaffApproval::PHONE_CHANGE)
        ->and($approval->requested_by)->toBe($this->requester->id)
        ->and($approval->new_phone_enc)->toBe(FORMER_ADMIN_NEW)
        ->and(AccessFixtures::audits('staff_approval.requested'))->toHaveCount(1);
    formerAdminUntouched($this->target, $device, $pinHash);
});

it('refuses at the Action a phone change of a former admin without a second admin, and opens the request instead', function (): void {
    formerAdminRemoveAdm($this, $this->target);
    $device = formerAdminDevice($this->target);
    $pinHash = (string) formerAdminFresh($this->target)->pin_hash;
    $target = formerAdminFresh($this->target);

    expect(AccessFixtures::problem(fn () => app(ChangeStaffPhone::class)->handle($this->requester, $target, '01922222222', 'Lost SIM')))
        ->toBe('approver_required');
    formerAdminUntouched($this->target, $device, $pinHash);

    $approval = app(RequestStaffApproval::class)->phoneChange($this->requester, $target, '01922222222', 'Lost SIM');
    expect($approval->status)->toBe('pending')
        ->and($approval->action)->toBe(StaffApproval::PHONE_CHANGE);
    formerAdminUntouched($this->target, $device, $pinHash);
});

it('asks a second admin for the second step reset of a former admin, by the route and at the Action, and resets nothing at once', function (): void {
    formerAdminRemoveAdm($this, $this->target);
    $device = formerAdminDevice($this->target);
    $pinHash = (string) formerAdminFresh($this->target)->pin_hash;
    $target = formerAdminFresh($this->target);

    expect(fn () => app(ResetSecondStep::class)->handle($this->requester, $target, 'Lost phone'))->toThrow(AuthorizationException::class);
    formerAdminUntouched($this->target, $device, $pinHash);

    $response = formerAdminAskReset($this, $this->target);

    $response->assertStatus(303);
    formerAdminAssertToast($response, 'admin_access.toast.approval_requested');
    $approval = StaffApproval::query()->where('target_user_id', $this->target->id)->where('status', 'pending')->sole();
    expect($approval->action)->toBe(StaffApproval::SECOND_STEP_RESET)
        ->and($approval->requested_by)->toBe($this->requester->id);
    formerAdminUntouched($this->target, $device, $pinHash);
});

it('asks a second admin for both changes of a former admin who is also locked (both rules together)', function (): void {
    formerAdminRemoveAdm($this, $this->target);
    $this->postJson("/admin/staff/{$this->target->id}/lock", ['reason' => 'Left the company'])->assertStatus(303);
    expect(formerAdminFresh($this->target)->status)->toBe('locked');
    $device = formerAdminDevice($this->target);
    $pinHash = (string) formerAdminFresh($this->target)->pin_hash;
    $target = formerAdminFresh($this->target);

    expect(AccessFixtures::problem(fn () => app(ChangeStaffPhone::class)->handle($this->requester, $target, '01922222222', 'Lost SIM')))
        ->toBe('approver_required');
    expect(fn () => app(ResetSecondStep::class)->handle($this->requester, $target, 'Lost phone'))->toThrow(AuthorizationException::class);
    formerAdminAssertToast(formerAdminAskPhone($this, $this->target)->assertStatus(303), 'admin_access.toast.approval_requested');
    formerAdminAssertToast(formerAdminAskReset($this, $this->target)->assertStatus(303), 'admin_access.toast.approval_requested');

    $actions = StaffApproval::query()->where('target_user_id', $this->target->id)->where('status', 'pending')->orderBy('action')->pluck('action')->all();
    expect($actions)->toBe([StaffApproval::SECOND_STEP_RESET, StaffApproval::PHONE_CHANGE])
        ->and(formerAdminFresh($this->target)->status)->toBe('locked');
    formerAdminUntouched($this->target, $device, $pinHash);
});

it('lets a second admin approve the requests of a former admin: the phone change and the reset run then, with that consent', function (): void {
    formerAdminRemoveAdm($this, $this->target);
    formerAdminAskPhone($this, $this->target)->assertStatus(303);
    $phone = StaffApproval::query()->where('target_user_id', $this->target->id)->where('status', 'pending')->sole();

    AccessFixtures::signIn($this->approver);
    $this->postJson("/admin/staff-approvals/{$phone->id}/approve", ['phone' => '01922222222'])->assertStatus(303);

    $resetAfter = json_decode((string) DB::table('audit_logs')->where('action', 'two_factor.reset_by_admin')->value('after'), true);
    $after = formerAdminFresh($this->target);
    expect($after->phone_enc)->toBe(FORMER_ADMIN_NEW)
        ->and($after->pin_hash)->toBeNull()
        ->and(DB::table('user_two_factor')->where('user_id', $this->target->id)->value('enrol_until'))->not->toBeNull()
        ->and(StaffApproval::query()->findOrFail($phone->id)->status)->toBe('approved')
        ->and(StaffApproval::query()->findOrFail($phone->id)->decided_by)->toBe($this->approver->id)
        ->and(AccessFixtures::audits('staff.phone_changed'))->toHaveCount(1)
        ->and($resetAfter['approved_by_id'] ?? null)->toBe($this->approver->id);

    // The reset alone, asked again by A once the new holder enrolled, also runs on B's approval.
    DB::table('users')->where('id', $this->target->id)->update(['pin_hash' => formerAdminFresh($this->requester)->pin_hash]);
    DB::table('user_two_factor')->where('user_id', $this->target->id)->update(['enrol_until' => null, 'enrol_opened_by' => null]);
    AccessFixtures::signIn($this->requester);
    formerAdminAskReset($this, $this->target)->assertStatus(303);
    $reset = StaffApproval::query()->where('target_user_id', $this->target->id)->where('status', 'pending')->sole();
    AccessFixtures::signIn($this->approver);
    $this->postJson("/admin/staff-approvals/{$reset->id}/approve")->assertStatus(303);

    expect(StaffApproval::query()->findOrFail($reset->id)->status)->toBe('approved')
        ->and(formerAdminFresh($this->target)->pin_hash)->toBeNull()
        ->and(AccessFixtures::audits('two_factor.reset_by_admin'))->toHaveCount(2);
});

it('still runs an approval asked while the target held ADM when ADM was removed before it is spent (not approval_stale)', function (): void {
    formerAdminAskPhone($this, $this->target)->assertStatus(303);
    $approval = StaffApproval::query()->where('target_user_id', $this->target->id)->where('status', 'pending')->sole();
    formerAdminRemoveAdm($this, $this->target);

    AccessFixtures::signIn($this->approver);
    $response = $this->postJson("/admin/staff-approvals/{$approval->id}/approve", ['phone' => '01922222222']);

    $response->assertStatus(303);
    expect(formerAdminFresh($this->target)->phone_enc)->toBe(FORMER_ADMIN_NEW)
        ->and(StaffApproval::query()->findOrFail($approval->id)->status)->toBe('approved')
        ->and(StaffApproval::query()->findOrFail($approval->id)->decided_by)->toBe($this->approver->id)
        ->and(AccessFixtures::audits('staff.phone_changed'))->toHaveCount(1);
});

it('keeps a staff member who never held ADM as before: the phone change and the reset run at once (decision 54)', function (): void {
    $staff = AccessFixtures::staff(['FIN'], 'Finance Staff');
    // Another role held and revoked does not count: only ADM does.
    DB::table('user_roles')->insert(['user_id' => $staff->id, 'role_id' => AccessFixtures::role('OPS')->id, 'revoked_at' => now()]);
    $device = formerAdminDevice($staff);

    $phone = formerAdminAskPhone($this, $staff);
    $phone->assertStatus(303);
    formerAdminAssertToast($phone, 'admin_access.toast.phone_changed');
    expect(formerAdminFresh($staff)->phone_enc)->toBe(FORMER_ADMIN_NEW)
        ->and(DeviceSession::query()->findOrFail($device->id)->revoked_at)->not->toBeNull()
        ->and(StaffApproval::query()->count())->toBe(0);

    DB::table('users')->where('id', $staff->id)->update(['pin_hash' => formerAdminFresh($this->requester)->pin_hash]);
    DB::table('user_two_factor')->where('user_id', $staff->id)->update(['enrol_until' => null, 'enrol_opened_by' => null]);
    $reset = formerAdminAskReset($this, $staff);
    $reset->assertStatus(303);
    formerAdminAssertToast($reset, 'admin_access.toast.second_step_reset');
    expect(formerAdminFresh($staff)->pin_hash)->toBeNull()
        ->and(StaffApproval::query()->count())->toBe(0)
        ->and(AccessFixtures::problem(fn () => app(RequestStaffApproval::class)->secondStepReset($this->requester, formerAdminFresh($staff), 'Lost phone')))
        ->toBe('approval_not_needed');

    // At the Action too: no consent needed.
    $other = AccessFixtures::staff(['OPS'], 'Operations Staff');
    app(ChangeStaffPhone::class)->handle($this->requester, $other, '01933333333', 'Lost SIM');
    expect(formerAdminFresh($other)->phone_enc)->toBe('+8801933333333');
});

it('shows the second admin path on the staff page of a former admin, and none on a staff member who never held ADM', function (): void {
    $staff = AccessFixtures::staff(['OPS'], 'Operations Staff');
    $before = formerAdminProps($this, $this->target);
    formerAdminRemoveAdm($this, $this->target);

    $former = formerAdminProps($this, $this->target);
    $never = formerAdminProps($this, $staff);

    expect($before['needsApprover'])->toBeTrue()
        ->and($former['needsApprover'])->toBeTrue()
        ->and($former['roles']['codes'])->toBe(['OPS'])
        ->and($former['actions']['changePhone'])->toBe(url("/admin/staff/{$this->target->id}/phone"))
        ->and($former['actions']['resetSecondStep'])->toBe(url("/admin/staff/{$this->target->id}/reset-second-step"))
        ->and($never['needsApprover'])->toBeFalse();

    // The two buttons the page shows answer as it says: a request, not the change.
    formerAdminAssertToast(formerAdminAskPhone($this, $this->target)->assertStatus(303), 'admin_access.toast.approval_requested');
    formerAdminAssertToast(formerAdminAskReset($this, $this->target)->assertStatus(303), 'admin_access.toast.approval_requested');
    $after = formerAdminProps($this, $this->target);
    $actions = array_column($after['approvals'], 'action');
    sort($actions);
    expect($actions)->toBe(['second_step_reset', 'staff_phone_change'])
        ->and(formerAdminFresh($this->target)->phone_enc)->toBe(FORMER_ADMIN_OLD);
});
