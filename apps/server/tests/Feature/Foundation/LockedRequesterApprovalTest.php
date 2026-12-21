<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Models\User;
use App\Modules\Foundation\Actions\DecideStaffApproval;
use App\Modules\Foundation\Actions\RequestStaffApproval;
use App\Modules\Foundation\Models\StaffApproval;
use App\Modules\Foundation\Support\TwoStepRoles;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AccessFixtures;

/*
 * WP-09 verifier round 3, finding R3-L1 (LOW): a role grant request (staff_roles_admin_grant) still ran when a second
 * admin approved it after its requester was locked. DecideStaffApproval runs SetStaffRoles again as the requester with
 * the approver's consent, and on that path SetStaffRoles asked only the requester's permission, never
 * StaffApprovals::isActiveAdmin. The pinned rule of LockedAdminApprovalTest is "a locked admin never asks and never
 * approves"; departure R1-H1 says isActiveAdmin is the question for the actor, and on an approval the requester is the
 * actor. A phone change or a second step reset asked by the same locked requester is refused at the approval: 403, the
 * request row left exactly as it was (pending, undecided, no audit row), nothing on the account changed. A role grant
 * must answer the same, and each refusal says what was refused (a phone change, a reset, a role grant), in bn and en.
 *
 * Admins A (locks C), B (approves), C (asks, then is locked through the real lock route, as the verifier did) and X (the
 * admin whose number or second step C asks to change); T a staff member (OPS) for whom C asks ADM.
 */

const LOCKED_REQUESTER_OLD = '+8801711111111';

const LOCKED_REQUESTER_NEW = '+8801922222222';

const LOCKED_REQUESTER_GRANT_WORDS = 'admin_access.forbidden.admin_grant_needs_active_admin';

const LOCKED_REQUESTER_PHONE_WORDS = 'admin_access.forbidden.phone_change_needs_active_admin';

const LOCKED_REQUESTER_RESET_WORDS = 'admin_access.forbidden.reset_needs_active_admin';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->locker = AccessFixtures::staff(['ADM'], 'Admin A');
    $this->approver = AccessFixtures::staff(['ADM'], 'Admin B');
    $this->requester = AccessFixtures::staff(['ADM'], 'Admin C');
    $this->adminTarget = AccessFixtures::staff(['ADM'], 'Admin X');
    $this->adminTarget->forceFill(['phone_enc' => LOCKED_REQUESTER_OLD, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, LOCKED_REQUESTER_OLD)])->save();
    $this->staffTarget = AccessFixtures::staff(['OPS'], 'Staff T');
    AccessFixtures::signIn($this->requester);
});

function lockedRequesterFresh(User $user): User
{
    return User::query()->findOrFail($user->id);
}

function lockedRequesterOpen(User $target, string $action): StaffApproval
{
    return StaffApproval::query()->where('target_user_id', $target->id)->where('action', $action)->where('status', 'pending')->sole();
}

/** The signed-in admin asks ADM for $target through the roles route: another usable admin exists, so it waits (decision B). */
function lockedRequesterAskGrant(mixed $test, User $target): StaffApproval
{
    $test->putJson("/admin/staff/{$target->id}/roles", [
        'roles' => ['ADM', 'OPS'], 'rolesVersion' => AccessFixtures::rolesVersion($target), 'reason' => 'Night shift lead',
    ])->assertStatus(303);

    return lockedRequesterOpen($target, StaffApproval::ROLES_ADMIN_GRANT);
}

/** The signed-in admin asks a new number for the admin $target: a pending request (decision 54, FIX-1). */
function lockedRequesterAskPhone(mixed $test, User $target): StaffApproval
{
    $test->postJson("/admin/staff/{$target->id}/phone", ['phone' => '01922222222', 'phoneAgain' => '01922222222', 'reason' => 'Lost SIM'])
        ->assertStatus(303);

    return lockedRequesterOpen($target, StaffApproval::PHONE_CHANGE);
}

/** The signed-in admin asks a second step reset of the admin $target: a pending request (FIX-1). */
function lockedRequesterAskReset(mixed $test, User $target): StaffApproval
{
    $test->postJson("/admin/staff/{$target->id}/reset-second-step", ['reason' => 'Lost phone'])->assertStatus(303);

    return lockedRequesterOpen($target, StaffApproval::SECOND_STEP_RESET);
}

/** Admin A locks C through the real lock route, then B signs in (a fresh step-up) to decide. */
function lockedRequesterLockThenApprover(mixed $test): void
{
    AccessFixtures::signIn($test->locker);
    $test->postJson("/admin/staff/{$test->requester->id}/lock", ['reason' => 'Session looks stolen'])->assertStatus(303);
    expect(lockedRequesterFresh($test->requester)->status)->toBe('locked');
    AccessFixtures::signIn($test->approver);
}

/** @return array<string, mixed> the request row as stored: status, decider, times */
function lockedRequesterRow(StaffApproval $approval): array
{
    return (array) DB::table('staff_approvals')->where('id', $approval->id)
        ->select(['status', 'decided_by', 'decided_at', 'updated_at', 'expires_at'])->first();
}

/** @return list<string> the active role codes of $user, sorted */
function lockedRequesterCodes(User $user): array
{
    $codes = app(TwoStepRoles::class)->activeCodes($user->id);
    sort($codes);

    return $codes;
}

/** Every ADM grant row of $user, active or revoked. */
function lockedRequesterAdmRows(User $user): int
{
    return DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
        ->where('user_roles.user_id', $user->id)->where('roles.code', 'ADM')->count();
}

/** The exception a call threw, or null when it passed. */
function lockedRequesterThrown(Closure $call): ?Throwable
{
    try {
        $call();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

/**
 * The words of $key, in either language; the key must exist in both.
 *
 * @return list<string>
 */
function lockedRequesterWords(string $key): array
{
    $words = [trans($key, [], 'en'), trans($key, [], 'bn')];
    expect($words[0])->not->toBe($key)
        ->and($words[1])->not->toBe($key);

    return $words;
}

/** @param  TestResponse<Response>  $response */
function lockedRequesterAssertWords(TestResponse $response, string $key): void
{
    expect($response->json('message'))->toBeIn(lockedRequesterWords($key));
}

/**
 * The request is exactly as the requester left it: pending, undecided, no approval audited.
 *
 * @param  array<string, mixed>  $before
 */
function lockedRequesterUnchanged(StaffApproval $approval, array $before): void
{
    expect(lockedRequesterRow($approval))->toBe($before)
        ->and($before['status'])->toBe('pending')
        ->and($before['decided_by'])->toBeNull()
        ->and($before['decided_at'])->toBeNull()
        ->and(AccessFixtures::audits('staff_approval.approved'))->toHaveCount(0)
        ->and(AccessFixtures::audits('staff_approval.refused'))->toHaveCount(0)
        ->and(AccessFixtures::audits('staff_approval.expired'))->toHaveCount(0);
}

/** Nothing on the admin X changed: the number, the PIN, no enrolment window, no change audited, no text to the new number. */
function lockedRequesterAdminUntouched(User $target, string $pinHash): void
{
    $fresh = lockedRequesterFresh($target);
    expect($fresh->phone_enc)->toBe(LOCKED_REQUESTER_OLD)
        ->and($fresh->pin_hash)->toBe($pinHash)
        ->and(DB::table('user_two_factor')->where('user_id', $target->id)->value('enrol_until'))->toBeNull()
        ->and(AccessFixtures::audits('staff.phone_changed'))->toHaveCount(0)
        ->and(AccessFixtures::audits('two_factor.reset_by_admin'))->toHaveCount(0)
        ->and(AccessFixtures::texts(LOCKED_REQUESTER_NEW))->toBe([]);
}

it('refuses by HTTP the approval of a role grant whose requester was locked after asking: 403 with the role grant words, T gets no ADM, the request left as it was', function (): void {
    $approval = lockedRequesterAskGrant($this, $this->staffTarget);
    $before = lockedRequesterRow($approval);
    lockedRequesterLockThenApprover($this);

    $response = $this->postJson("/admin/staff-approvals/{$approval->id}/approve");

    $response->assertForbidden();
    lockedRequesterAssertWords($response, LOCKED_REQUESTER_GRANT_WORDS);
    expect(lockedRequesterCodes($this->staffTarget))->toBe(['OPS'])
        ->and(lockedRequesterAdmRows($this->staffTarget))->toBe(0)
        ->and(AccessFixtures::audits('staff.roles_changed'))->toHaveCount(0)
        ->and(AccessFixtures::notices($this->approver, 'security.admin_role_granted'))->toBe(0);
    lockedRequesterUnchanged($approval, $before);
});

it('refuses the same at the Action: DecideStaffApproval throws AuthorizationException with the role grant words and writes nothing', function (): void {
    $approval = lockedRequesterAskGrant($this, $this->staffTarget);
    $before = lockedRequesterRow($approval);
    lockedRequesterLockThenApprover($this);

    $thrown = lockedRequesterThrown(fn () => app(DecideStaffApproval::class)->approve(lockedRequesterFresh($this->approver), StaffApproval::query()->findOrFail($approval->id)));

    expect($thrown)->toBeInstanceOf(AuthorizationException::class)
        ->and($thrown?->getMessage())->toBeIn(lockedRequesterWords(LOCKED_REQUESTER_GRANT_WORDS))
        ->and(lockedRequesterCodes($this->staffTarget))->toBe(['OPS'])
        ->and(lockedRequesterAdmRows($this->staffTarget))->toBe(0)
        ->and(AccessFixtures::audits('staff.roles_changed'))->toHaveCount(0);
    lockedRequesterUnchanged($approval, $before);
});

it('answers the locked requester\'s phone change approval with words that fit a phone change, by HTTP and at the Action', function (): void {
    $approval = lockedRequesterAskPhone($this, $this->adminTarget);
    $pinHash = (string) lockedRequesterFresh($this->adminTarget)->pin_hash;
    $before = lockedRequesterRow($approval);
    lockedRequesterLockThenApprover($this);

    $response = $this->postJson("/admin/staff-approvals/{$approval->id}/approve", ['phone' => '01922222222']);
    $thrown = lockedRequesterThrown(fn () => app(DecideStaffApproval::class)->approve(lockedRequesterFresh($this->approver), StaffApproval::query()->findOrFail($approval->id), '01922222222'));

    $response->assertForbidden();
    lockedRequesterAssertWords($response, LOCKED_REQUESTER_PHONE_WORDS);
    expect($thrown)->toBeInstanceOf(AuthorizationException::class)
        ->and($thrown?->getMessage())->toBeIn(lockedRequesterWords(LOCKED_REQUESTER_PHONE_WORDS));
    lockedRequesterUnchanged($approval, $before);
    lockedRequesterAdminUntouched($this->adminTarget, $pinHash);
});

it('answers the locked requester\'s second step reset approval with words that fit a reset, by HTTP and at the Action', function (): void {
    $approval = lockedRequesterAskReset($this, $this->adminTarget);
    $pinHash = (string) lockedRequesterFresh($this->adminTarget)->pin_hash;
    $before = lockedRequesterRow($approval);
    lockedRequesterLockThenApprover($this);

    $response = $this->postJson("/admin/staff-approvals/{$approval->id}/approve");
    $thrown = lockedRequesterThrown(fn () => app(DecideStaffApproval::class)->approve(lockedRequesterFresh($this->approver), StaffApproval::query()->findOrFail($approval->id)));

    $response->assertForbidden();
    lockedRequesterAssertWords($response, LOCKED_REQUESTER_RESET_WORDS);
    expect($thrown)->toBeInstanceOf(AuthorizationException::class)
        ->and($thrown?->getMessage())->toBeIn(lockedRequesterWords(LOCKED_REQUESTER_RESET_WORDS));
    lockedRequesterUnchanged($approval, $before);
    lockedRequesterAdminUntouched($this->adminTarget, $pinHash);
});

it('gives a locked admin who asks for a second step reset the same reset words at the Action', function (): void {
    lockedRequesterLockThenApprover($this);

    $thrown = lockedRequesterThrown(fn () => app(RequestStaffApproval::class)->secondStepReset(lockedRequesterFresh($this->requester), $this->adminTarget, 'Lost phone'));

    expect($thrown)->toBeInstanceOf(AuthorizationException::class)
        ->and($thrown?->getMessage())->toBeIn(lockedRequesterWords(LOCKED_REQUESTER_RESET_WORDS))
        ->and(StaffApproval::query()->count())->toBe(0);
});

it('pin: still runs the role grant of an ACTIVE requester when another admin approves it', function (): void {
    $approval = lockedRequesterAskGrant($this, $this->staffTarget);
    AccessFixtures::signIn($this->approver);

    $this->postJson("/admin/staff-approvals/{$approval->id}/approve")->assertStatus(303);

    $decided = StaffApproval::query()->findOrFail($approval->id);
    expect(lockedRequesterCodes($this->staffTarget))->toBe(['ADM', 'OPS'])
        ->and($decided->status)->toBe('approved')
        ->and($decided->decided_by)->toBe($this->approver->id)
        ->and(AccessFixtures::audits('staff.roles_changed'))->toHaveCount(1)
        ->and(DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_roles.user_id', $this->staffTarget->id)
            ->where('roles.code', 'ADM')->whereNull('user_roles.revoked_at')->value('user_roles.granted_by'))->toBe($this->requester->id);
});

it('pin: the locked requester\'s phone change approval still answers 403 and leaves the request and the account as they were', function (): void {
    $approval = lockedRequesterAskPhone($this, $this->adminTarget);
    $pinHash = (string) lockedRequesterFresh($this->adminTarget)->pin_hash;
    $before = lockedRequesterRow($approval);
    lockedRequesterLockThenApprover($this);

    $this->postJson("/admin/staff-approvals/{$approval->id}/approve", ['phone' => '01922222222'])->assertForbidden();
    expect(fn () => app(DecideStaffApproval::class)->approve(lockedRequesterFresh($this->approver), StaffApproval::query()->findOrFail($approval->id), '01922222222'))
        ->toThrow(AuthorizationException::class);

    lockedRequesterUnchanged($approval, $before);
    lockedRequesterAdminUntouched($this->adminTarget, $pinHash);
});
