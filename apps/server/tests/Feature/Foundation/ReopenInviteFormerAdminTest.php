<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Foundation\Actions\ReopenInvite;
use App\Modules\Foundation\Models\StaffApproval;
use App\Modules\Foundation\Support\StaffTexts;
use App\Modules\Foundation\Support\TwoStepRoles;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AccessFixtures;
use Tests\Support\SettingsFixtures;

/*
 * WP-09 verifier round 3, finding R3-L2 (LOW): ReopenInvite refused only an account that holds ADM NOW. An admin's
 * approved second step reset (a second admin approved it) that lapsed unused could not be reopened while the account
 * held ADM (409), but the same admin could take ADM away alone (decision 37 allows it) and then reopen alone: a new
 * 24 hour window, enrol_opened_by that admin, no staff_approvals row. Decision 54 with the owner's decision A says an
 * account that EVER held ADM waits for a second admin, and "removing ADM first is no way around it"; ReopenInvite's own
 * rule says an admin's window opens only through a second step reset, which asks a second admin to approve. So
 * ReopenInvite asks StaffApprovals::needsSecondAdmin() (the one place for target checks) and refuses such an account
 * with the 409 a current admin gets; the staff page closes its reopen button the same way.
 *
 * Admins A (signed in: asks resets, removes ADM, reopens) and B (approves resets); R an admin whose ADM is taken away
 * through the real roles route; N a staff member who never held ADM.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = AccessFixtures::staff(['ADM'], 'Admin A');
    $this->approver = AccessFixtures::staff(['ADM'], 'Admin B');
    $this->former = AccessFixtures::staff(['ADM'], 'Admin R');
    $this->never = AccessFixtures::staff(['OPS'], 'Staff N');
    AccessFixtures::signIn($this->admin);
});

function reopenFormerFresh(User $user): User
{
    return User::query()->findOrFail($user->id);
}

/** Admin A takes ADM from $target through the roles route (decision 37: one admin may), leaving OPS. */
function reopenFormerRemoveAdm(mixed $test, User $target): void
{
    AccessFixtures::signIn($test->admin);
    $test->putJson("/admin/staff/{$target->id}/roles", [
        'roles' => ['OPS'], 'rolesVersion' => AccessFixtures::rolesVersion($target), 'reason' => 'Moves to operations',
    ])->assertStatus(303);
    expect(app(TwoStepRoles::class)->activeCodes($target->id))->toBe(['OPS'])
        ->and(DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('user_roles.user_id', $target->id)->where('roles.code', 'ADM')->whereNotNull('user_roles.revoked_at')->count())->toBe(1);
}

/** @return array<string, mixed> the enrolment window of $user as stored */
function reopenFormerWindow(User $user): array
{
    return (array) DB::table('user_two_factor')->where('user_id', $user->id)
        ->select(['enabled', 'enrol_until', 'enrol_opened_by', 'updated_at'])->first();
}

/** The window of $user was opened by A and has ended (it lapsed unused). */
function reopenFormerAssertLapsed(mixed $test, User $user): void
{
    $window = reopenFormerWindow($user);
    expect(reopenFormerFresh($user)->pin_hash)->toBeNull()
        ->and($window['enrol_opened_by'])->toBe($test->admin->id)
        ->and(CarbonImmutable::parse((string) $window['enrol_until'])->lessThan(CarbonImmutable::now()))->toBeTrue();
}

/**
 * A asks the second step reset of the admin account $target and B approves it (FIX-1, decision A): the PIN is cleared
 * and a 24 hour window opens, opened by A. The window then lapses unused and A signs in again (a fresh step-up).
 */
function reopenFormerApprovedResetLapses(mixed $test, User $target): void
{
    AccessFixtures::signIn($test->admin);
    $test->postJson("/admin/staff/{$target->id}/reset-second-step", ['reason' => 'Lost phone'])->assertStatus(303);
    $approval = StaffApproval::query()->where('target_user_id', $target->id)->where('action', StaffApproval::SECOND_STEP_RESET)
        ->where('status', 'pending')->sole();
    AccessFixtures::signIn($test->approver);
    $test->postJson("/admin/staff-approvals/{$approval->id}/approve")->assertStatus(303);
    expect(StaffApproval::query()->findOrFail($approval->id)->status)->toBe('approved');

    $test->clock->advance('25 hours');
    AccessFixtures::signIn($test->admin);
    reopenFormerAssertLapsed($test, $target);
}

/** A resets the second step of a never-admin at once (no approval asked), and the window lapses unused. */
function reopenFormerResetAloneLapses(mixed $test, User $target): void
{
    AccessFixtures::signIn($test->admin);
    $test->postJson("/admin/staff/{$target->id}/reset-second-step", ['reason' => 'Lost phone'])->assertStatus(303);
    expect(StaffApproval::query()->where('target_user_id', $target->id)->count())->toBe(0);

    $test->clock->advance('25 hours');
    AccessFixtures::signIn($test->admin);
    reopenFormerAssertLapsed($test, $target);
}

/** @return TestResponse<Response> A reopens the invite of $target through the route */
function reopenFormerReopen(mixed $test, User $target): TestResponse
{
    return $test->postJson("/admin/staff/{$target->id}/reopen-invite", ['reason' => 'Text missed']);
}

/** @return array<string, mixed> the props of the staff page of $target, as the browser gets them */
function reopenFormerProps(mixed $test, User $target): array
{
    $response = $test->withHeaders(SettingsFixtures::inertia())->get("/admin/staff/{$target->id}");
    $response->assertOk();
    expect($response->json('component'))->toBe('admin/staff/show');
    $test->flushHeaders();

    return $response->json('props');
}

/** How many invite texts went to the number of $user. */
function reopenFormerInvites(User $user): int
{
    return count(AccessFixtures::texts((string) reopenFormerFresh($user)->phone_enc, StaffTexts::INVITE));
}

/**
 * A refused reopen wrote nothing: the same window and opener, no audit row, no invite text.
 *
 * @param  array<string, mixed>  $window
 */
function reopenFormerNothingWritten(User $target, array $window, int $invites): void
{
    expect(reopenFormerWindow($target))->toBe($window)
        ->and(AccessFixtures::audits('staff.invite_reopened'))->toHaveCount(0)
        ->and(reopenFormerInvites($target))->toBe($invites);
}

it('refuses to reopen the invite of a former admin whose approved reset window lapsed: 409 not_an_open_invite, nothing written, by HTTP and at the Action', function (): void {
    reopenFormerRemoveAdm($this, $this->former);
    reopenFormerApprovedResetLapses($this, $this->former);
    $window = reopenFormerWindow($this->former);
    $invites = reopenFormerInvites($this->former);

    reopenFormerReopen($this, $this->former)->assertStatus(409)->assertJsonPath('code', 'not_an_open_invite');
    $atAction = AccessFixtures::problem(fn () => app(ReopenInvite::class)->handle($this->admin, reopenFormerFresh($this->former), 'Text missed'));

    expect($atAction)->toBe('not_an_open_invite');
    reopenFormerNothingWritten($this->former, $window, $invites);
});

it('refuses the same after one admin removes ADM alone from a current admin whose approved reset window lapsed', function (): void {
    reopenFormerApprovedResetLapses($this, $this->former);
    $window = reopenFormerWindow($this->former);
    $invites = reopenFormerInvites($this->former);
    reopenFormerReopen($this, $this->former)->assertStatus(409)->assertJsonPath('code', 'not_an_open_invite');

    reopenFormerRemoveAdm($this, $this->former);
    $response = reopenFormerReopen($this, $this->former);
    $atAction = AccessFixtures::problem(fn () => app(ReopenInvite::class)->handle($this->admin, reopenFormerFresh($this->former), 'Text missed'));

    $response->assertStatus(409)->assertJsonPath('code', 'not_an_open_invite');
    expect($atAction)->toBe('not_an_open_invite')
        ->and(StaffApproval::query()->where('target_user_id', $this->former->id)->where('status', 'pending')->count())->toBe(0);
    reopenFormerNothingWritten($this->former, $window, $invites);
});

it('closes the reopen button on the staff page of a former admin, as for a current admin', function (): void {
    reopenFormerRemoveAdm($this, $this->former);
    reopenFormerApprovedResetLapses($this, $this->former);

    $props = reopenFormerProps($this, $this->former);

    expect($props['needsApprover'])->toBeTrue()
        ->and($props['secondStep']['enrolled'])->toBeFalse()
        ->and($props['profile']['status'])->toBe('active')
        ->and($props['actions']['reopenInvite'])->toBeNull()
        ->and($props['actions']['resetSecondStep'])->toBe(url("/admin/staff/{$this->former->id}/reset-second-step"));
});

it('pin: still reopens the invite of a staff member who never held ADM, and the page offers it', function (): void {
    reopenFormerResetAloneLapses($this, $this->never);
    $invites = reopenFormerInvites($this->never);
    $props = reopenFormerProps($this, $this->never);

    reopenFormerReopen($this, $this->never)->assertStatus(303);

    $window = reopenFormerWindow($this->never);
    expect($props['needsApprover'])->toBeFalse()
        ->and($props['actions']['reopenInvite'])->toBe(url("/admin/staff/{$this->never->id}/reopen-invite"))
        ->and(CarbonImmutable::parse((string) $window['enrol_until'])->equalTo(CarbonImmutable::now()->addHours(24)))->toBeTrue()
        ->and($window['enrol_opened_by'])->toBe($this->admin->id)
        ->and(AccessFixtures::audits('staff.invite_reopened'))->toHaveCount(1)
        ->and(reopenFormerInvites($this->never))->toBe($invites + 1);
});

it('pin: still refuses to reopen the invite of a current admin, and the page closes it', function (): void {
    reopenFormerApprovedResetLapses($this, $this->former);
    $window = reopenFormerWindow($this->former);
    $invites = reopenFormerInvites($this->former);
    $props = reopenFormerProps($this, $this->former);

    reopenFormerReopen($this, $this->former)->assertStatus(409)->assertJsonPath('code', 'not_an_open_invite');

    expect($props['actions']['reopenInvite'])->toBeNull()
        ->and(AccessFixtures::problem(fn () => app(ReopenInvite::class)->handle($this->admin, reopenFormerFresh($this->former), 'Text missed')))
        ->toBe('not_an_open_invite');
    reopenFormerNothingWritten($this->former, $window, $invites);
});
