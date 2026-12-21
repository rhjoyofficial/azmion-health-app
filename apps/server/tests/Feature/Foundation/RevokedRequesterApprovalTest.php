<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Models\User;
use App\Modules\Foundation\Actions\ChangeStaffPhone;
use App\Modules\Foundation\Actions\DecideStaffApproval;
use App\Modules\Foundation\Actions\RequestStaffApproval;
use App\Modules\Foundation\Actions\SetStaffRoles;
use App\Modules\Foundation\Models\StaffApproval;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Foundation\Support\TwoStepRoles;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AccessFixtures;

/*
 * WP-09 follow-ups after the merge (21 Dec 2026), items 1 and 3.
 *
 * Item 1, verifier round 3c finding R3C-L1 (LOW, words): when the requester lost ADM (revoked, not locked) before a
 * second admin approves, the approval of a phone change and of a role grant is refused correctly (403, nothing
 * written, the request pending and unchanged), but the answer is the English-only sentence of AccessGuard::check
 * ("This needs foundation.roles.manage."), because that check on the requester runs before the isActiveAdmin check.
 * The reset approval already answers in the reset words. Each must answer in the words of its own change, in bn and
 * en, with the same 403 and the same effect. The permission check of the normal (non-approval) path stays as it is.
 *
 * Item 3: the request openers did not ask StaffApprovals::isActiveAdmin of the requester when the request is made. A
 * holder of foundation.roles.manage without ADM (possible only by SQL today) could open a phone change request, or a
 * role grant request, that then fails at the approval. Refused at request time with the same 403 and the words of the
 * change, before any write: no staff_approvals row. An active admin still opens both requests.
 *
 * Admins A (takes ADM from C, or locks C), B (approves), C (asks) and X (the admin whose number or second step C asks
 * to change); T a staff member (OPS) for whom C asks ADM; M a staff member whose custom role OPSMGR holds
 * foundation.roles.manage (written by SQL: the role editor never adds that key), so M is no admin.
 */

const REVOKED_REQUESTER_OLD = '+8801711111111';

const REVOKED_REQUESTER_NEW = '+8801922222222';

const REVOKED_REQUESTER_GRANT_WORDS = 'admin_access.forbidden.admin_grant_needs_active_admin';

const REVOKED_REQUESTER_PHONE_WORDS = 'admin_access.forbidden.phone_change_needs_active_admin';

const REVOKED_REQUESTER_RESET_WORDS = 'admin_access.forbidden.reset_needs_active_admin';

/** Audit actions whose count must not move when a refusal writes nothing. */
const REVOKED_REQUESTER_AUDITS = [
    'staff.roles_changed', 'staff.phone_changed', 'two_factor.reset_by_admin', 'staff_approval.requested',
    'staff_approval.approved', 'staff_approval.refused', 'staff_approval.expired', 'staff_approval.cancelled',
];

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->remover = AccessFixtures::staff(['ADM'], 'Admin A');
    $this->approver = AccessFixtures::staff(['ADM'], 'Admin B');
    $this->requester = AccessFixtures::staff(['ADM'], 'Admin C');
    $this->adminTarget = AccessFixtures::staff(['ADM'], 'Admin X');
    $this->adminTarget->forceFill(['phone_enc' => REVOKED_REQUESTER_OLD, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, REVOKED_REQUESTER_OLD)])->save();
    $this->staffTarget = AccessFixtures::staff(['OPS'], 'Staff T');
    AccessFixtures::signIn($this->requester);
});

function revokedRequesterFresh(User $user): User
{
    return User::query()->findOrFail($user->id);
}

function revokedRequesterOpen(User $target, string $action): StaffApproval
{
    return StaffApproval::query()->where('target_user_id', $target->id)->where('action', $action)->where('status', 'pending')->sole();
}

/** The signed-in admin asks ADM for $target through the roles route: another usable admin exists, so it waits (decision B). */
function revokedRequesterAskGrant(mixed $test, User $target): StaffApproval
{
    $test->putJson("/admin/staff/{$target->id}/roles", [
        'roles' => ['ADM', 'OPS'], 'rolesVersion' => AccessFixtures::rolesVersion($target), 'reason' => 'Night shift lead',
    ])->assertStatus(303);

    return revokedRequesterOpen($target, StaffApproval::ROLES_ADMIN_GRANT);
}

/** The signed-in admin asks a new number for the admin $target: a pending request (decision 54, FIX-1). */
function revokedRequesterAskPhone(mixed $test, User $target): StaffApproval
{
    $test->postJson("/admin/staff/{$target->id}/phone", ['phone' => '01922222222', 'phoneAgain' => '01922222222', 'reason' => 'Lost SIM'])
        ->assertStatus(303);

    return revokedRequesterOpen($target, StaffApproval::PHONE_CHANGE);
}

/** The signed-in admin asks a second step reset of the admin $target: a pending request (FIX-1). */
function revokedRequesterAskReset(mixed $test, User $target): StaffApproval
{
    $test->postJson("/admin/staff/{$target->id}/reset-second-step", ['reason' => 'Lost phone'])->assertStatus(303);

    return revokedRequesterOpen($target, StaffApproval::SECOND_STEP_RESET);
}

/** Admin A takes ADM from C through the roles route (decision 37: one admin, no second approver), then B signs in. */
function revokedRequesterRemoveAdmThenApprover(mixed $test): void
{
    AccessFixtures::signIn($test->remover);
    $test->putJson("/admin/staff/{$test->requester->id}/roles", [
        'roles' => ['OPS'], 'rolesVersion' => AccessFixtures::rolesVersion($test->requester), 'reason' => 'Moves to operations',
    ])->assertStatus(303);
    expect(app(TwoStepRoles::class)->activeCodes($test->requester->id))->toBe(['OPS'])
        ->and(revokedRequesterFresh($test->requester)->status)->toBe('active');
    AccessFixtures::signIn($test->approver);
}

/** Admin A locks C through the real lock route, then B signs in. */
function revokedRequesterLockThenApprover(mixed $test): void
{
    AccessFixtures::signIn($test->remover);
    $test->postJson("/admin/staff/{$test->requester->id}/lock", ['reason' => 'Session looks stolen'])->assertStatus(303);
    expect(revokedRequesterFresh($test->requester)->status)->toBe('locked');
    AccessFixtures::signIn($test->approver);
}

/**
 * A staff member M whose only role, the custom OPSMGR, holds foundation.roles.manage (and, when asked, the reset key
 * too), written by SQL; M holds no ADM, so M is no admin. Signed in with a fresh step-up.
 */
function revokedRequesterManager(bool $withReset = false): User
{
    $role = AccessFixtures::customRole('OPS', 'OPSMGR');
    $keys = $withReset ? [PermissionKeys::ROLES_MANAGE, PermissionKeys::SECOND_STEP_RESET] : [PermissionKeys::ROLES_MANAGE];
    foreach ($keys as $key) {
        DB::table('role_permissions')->insertOrIgnore([
            'role_id' => $role->id, 'permission_id' => DB::table('permissions')->where('key', $key)->value('id'),
        ]);
    }
    $manager = AccessFixtures::staff(['OPSMGR'], 'Manager M');
    AccessFixtures::signIn($manager);

    return $manager;
}

/** @return array<string, mixed> the request row as stored: status, decider, times, the bound change */
function revokedRequesterRow(StaffApproval $approval): array
{
    return (array) DB::table('staff_approvals')->where('id', $approval->id)
        ->selectRaw("status, decided_by, decided_at, updated_at, expires_at, encode(payload_hash, 'hex') AS payload_hex, role_codes::text AS role_codes, reason")
        ->first();
}

/** @return array<string, int> how many audit rows each action of REVOKED_REQUESTER_AUDITS has */
function revokedRequesterAuditCounts(): array
{
    $counts = [];
    foreach (REVOKED_REQUESTER_AUDITS as $action) {
        $counts[$action] = count(AccessFixtures::audits($action));
    }

    return $counts;
}

/** @return list<string> the active role codes of $user, sorted */
function revokedRequesterCodes(User $user): array
{
    $codes = app(TwoStepRoles::class)->activeCodes($user->id);
    sort($codes);

    return $codes;
}

/** Every ADM grant row of $user, active or revoked. */
function revokedRequesterAdmRows(User $user): int
{
    return DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
        ->where('user_roles.user_id', $user->id)->where('roles.code', 'ADM')->count();
}

/** The exception a call threw, or null when it passed. */
function revokedRequesterThrown(Closure $call): ?Throwable
{
    try {
        $call();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

/** The words of $key in $locale; the key must exist there. */
function revokedRequesterWords(string $key, string $locale): string
{
    $words = trans($key, [], $locale);
    expect(is_string($words) && $words !== $key)->toBeTrue("no words for {$key} in {$locale}");

    return is_string($words) ? $words : '';
}

/**
 * A JSON request in the page language $locale (the `locale` cookie, as the browser sends it).
 *
 * @param  array<string, mixed>  $data
 * @return TestResponse<Response>
 */
function revokedRequesterSend(mixed $test, string $method, string $url, array $data, string $locale): TestResponse
{
    return $test->withCredentials()->withUnencryptedCookie('locale', $locale)->json($method, $url, $data);
}

/**
 * Approves $approval as the signed-in admin, in en and then in bn: each answer is 403 in the words of $key, exactly.
 *
 * @param  array<string, mixed>  $data
 */
function revokedRequesterRefusedInBoth(mixed $test, StaffApproval $approval, array $data, string $key): void
{
    foreach (['en', 'bn'] as $locale) {
        $response = revokedRequesterSend($test, 'POST', "/admin/staff-approvals/{$approval->id}/approve", $data, $locale);
        $response->assertForbidden();
        expect($response->json('message'))->toBe(revokedRequesterWords($key, $locale), "{$locale}: {$response->getContent()}");
    }
}

/**
 * The request is exactly as the requester left it (pending, undecided) and no audit row of a change or a decision.
 *
 * @param  array<string, mixed>  $before
 * @param  array<string, int>  $audits
 */
function revokedRequesterUnchanged(StaffApproval $approval, array $before, array $audits): void
{
    expect(revokedRequesterRow($approval))->toBe($before)
        ->and($before['status'])->toBe('pending')
        ->and($before['decided_by'])->toBeNull()
        ->and($before['decided_at'])->toBeNull()
        ->and(revokedRequesterAuditCounts())->toBe($audits);
}

/** Nothing on the admin X changed: the number, the PIN, no enrolment window, no text to the new number. */
function revokedRequesterAdminUntouched(User $target, string $pinHash): void
{
    $fresh = revokedRequesterFresh($target);
    expect($fresh->phone_enc)->toBe(REVOKED_REQUESTER_OLD)
        ->and($fresh->pin_hash)->toBe($pinHash)
        ->and(DB::table('user_two_factor')->where('user_id', $target->id)->value('enrol_until'))->toBeNull()
        ->and(AccessFixtures::texts(REVOKED_REQUESTER_NEW))->toBe([]);
}

// Item 1: a requester whose ADM was revoked after asking.

it('answers the approval of a phone change whose requester lost ADM after asking with the phone change words, in en and bn; nothing written, the request unchanged', function (): void {
    $approval = revokedRequesterAskPhone($this, $this->adminTarget);
    $pinHash = (string) revokedRequesterFresh($this->adminTarget)->pin_hash;
    $before = revokedRequesterRow($approval);
    revokedRequesterRemoveAdmThenApprover($this);
    $audits = revokedRequesterAuditCounts();

    revokedRequesterRefusedInBoth($this, $approval, ['phone' => '01922222222'], REVOKED_REQUESTER_PHONE_WORDS);

    revokedRequesterUnchanged($approval, $before, $audits);
    revokedRequesterAdminUntouched($this->adminTarget, $pinHash);
});

it('answers the approval of a role grant whose requester lost ADM after asking with the role grant words, in en and bn; T gets no ADM, the request unchanged', function (): void {
    $approval = revokedRequesterAskGrant($this, $this->staffTarget);
    $before = revokedRequesterRow($approval);
    revokedRequesterRemoveAdmThenApprover($this);
    $audits = revokedRequesterAuditCounts();

    revokedRequesterRefusedInBoth($this, $approval, [], REVOKED_REQUESTER_GRANT_WORDS);

    expect(revokedRequesterCodes($this->staffTarget))->toBe(['OPS'])
        ->and(revokedRequesterAdmRows($this->staffTarget))->toBe(0)
        ->and(AccessFixtures::notices($this->approver, 'security.admin_role_granted'))->toBe(0);
    revokedRequesterUnchanged($approval, $before, $audits);
});

it('refuses the same at the Action: DecideStaffApproval throws AuthorizationException with the words of each change and writes nothing', function (): void {
    $phone = revokedRequesterAskPhone($this, $this->adminTarget);
    $grant = revokedRequesterAskGrant($this, $this->staffTarget);
    $pinHash = (string) revokedRequesterFresh($this->adminTarget)->pin_hash;
    $beforePhone = revokedRequesterRow($phone);
    $beforeGrant = revokedRequesterRow($grant);
    revokedRequesterRemoveAdmThenApprover($this);
    $audits = revokedRequesterAuditCounts();
    $decide = app(DecideStaffApproval::class);

    $phoneThrown = revokedRequesterThrown(fn () => $decide->approve(revokedRequesterFresh($this->approver), StaffApproval::query()->findOrFail($phone->id), '01922222222'));
    $grantThrown = revokedRequesterThrown(fn () => $decide->approve(revokedRequesterFresh($this->approver), StaffApproval::query()->findOrFail($grant->id)));

    expect($phoneThrown)->toBeInstanceOf(AuthorizationException::class)
        ->and($phoneThrown?->getMessage())->toBeIn([revokedRequesterWords(REVOKED_REQUESTER_PHONE_WORDS, 'en'), revokedRequesterWords(REVOKED_REQUESTER_PHONE_WORDS, 'bn')])
        ->and($grantThrown)->toBeInstanceOf(AuthorizationException::class)
        ->and($grantThrown?->getMessage())->toBeIn([revokedRequesterWords(REVOKED_REQUESTER_GRANT_WORDS, 'en'), revokedRequesterWords(REVOKED_REQUESTER_GRANT_WORDS, 'bn')])
        ->and(revokedRequesterCodes($this->staffTarget))->toBe(['OPS']);
    revokedRequesterUnchanged($phone, $beforePhone, $audits);
    revokedRequesterUnchanged($grant, $beforeGrant, $audits);
    revokedRequesterAdminUntouched($this->adminTarget, $pinHash);
});

it('pin: the approval of a reset whose requester lost ADM after asking answers the reset words, in en and bn, and writes nothing', function (): void {
    $approval = revokedRequesterAskReset($this, $this->adminTarget);
    $pinHash = (string) revokedRequesterFresh($this->adminTarget)->pin_hash;
    $before = revokedRequesterRow($approval);
    revokedRequesterRemoveAdmThenApprover($this);
    $audits = revokedRequesterAuditCounts();

    revokedRequesterRefusedInBoth($this, $approval, [], REVOKED_REQUESTER_RESET_WORDS);

    revokedRequesterUnchanged($approval, $before, $audits);
    revokedRequesterAdminUntouched($this->adminTarget, $pinHash);
});

it('pin: a requester LOCKED after asking still gets the words of each change, in en and bn, and nothing is written', function (): void {
    $phone = revokedRequesterAskPhone($this, $this->adminTarget);
    $grant = revokedRequesterAskGrant($this, $this->staffTarget);
    $pinHash = (string) revokedRequesterFresh($this->adminTarget)->pin_hash;
    $beforePhone = revokedRequesterRow($phone);
    $beforeGrant = revokedRequesterRow($grant);
    revokedRequesterLockThenApprover($this);
    $audits = revokedRequesterAuditCounts();

    revokedRequesterRefusedInBoth($this, $phone, ['phone' => '01922222222'], REVOKED_REQUESTER_PHONE_WORDS);
    revokedRequesterRefusedInBoth($this, $grant, [], REVOKED_REQUESTER_GRANT_WORDS);

    expect(revokedRequesterCodes($this->staffTarget))->toBe(['OPS']);
    revokedRequesterUnchanged($phone, $beforePhone, $audits);
    revokedRequesterUnchanged($grant, $beforeGrant, $audits);
    revokedRequesterAdminUntouched($this->adminTarget, $pinHash);
});

it('pin: the normal path keeps its permission check: an account without foundation.roles.manage is refused with the same sentence as before', function (): void {
    $staff = AccessFixtures::staff(['OPS'], 'Staff O');
    AccessFixtures::signIn($staff);

    $phoneThrown = revokedRequesterThrown(fn () => app(ChangeStaffPhone::class)->handle($staff, $this->staffTarget, '01933333333', 'Lost SIM'));
    $rolesThrown = revokedRequesterThrown(fn () => app(SetStaffRoles::class)->handle($staff, $this->staffTarget, ['FIN'],
        AccessFixtures::rolesVersion($this->staffTarget), 'Finance'));

    expect($phoneThrown)->toBeInstanceOf(AuthorizationException::class)
        ->and($phoneThrown?->getMessage())->toBe('This needs foundation.roles.manage.')
        ->and($rolesThrown)->toBeInstanceOf(AuthorizationException::class)
        ->and($rolesThrown?->getMessage())->toBe('This needs foundation.roles.manage.')
        ->and(revokedRequesterCodes($this->staffTarget))->toBe(['OPS']);
});

// Item 3: the request openers ask isActiveAdmin of the requester when the request is made.

it('refuses a phone change request from a holder of foundation.roles.manage who is no admin: 403 with the phone change words, in en and bn, no request row', function (): void {
    revokedRequesterManager();
    $audits = revokedRequesterAuditCounts();

    foreach (['en', 'bn'] as $locale) {
        $response = revokedRequesterSend($this, 'POST', "/admin/staff/{$this->adminTarget->id}/phone",
            ['phone' => '01922222222', 'phoneAgain' => '01922222222', 'reason' => 'Lost SIM'], $locale);
        $response->assertForbidden();
        expect($response->json('message'))->toBe(revokedRequesterWords(REVOKED_REQUESTER_PHONE_WORDS, $locale), "{$locale}: {$response->getContent()}");
    }

    expect(StaffApproval::query()->count())->toBe(0)
        ->and(revokedRequesterAuditCounts())->toBe($audits)
        ->and(AccessFixtures::notices($this->approver, 'security.staff_approval_requested'))->toBe(0)
        ->and(AccessFixtures::notices($this->adminTarget, 'security.staff_phone_change_requested'))->toBe(0)
        ->and(revokedRequesterFresh($this->adminTarget)->phone_enc)->toBe(REVOKED_REQUESTER_OLD);
});

it('refuses a role grant request from a holder of foundation.roles.manage who is no admin: 403 with the role grant words, in en and bn, no request row', function (): void {
    revokedRequesterManager();
    $audits = revokedRequesterAuditCounts();

    foreach (['en', 'bn'] as $locale) {
        $response = revokedRequesterSend($this, 'PUT', "/admin/staff/{$this->staffTarget->id}/roles",
            ['roles' => ['ADM', 'OPS'], 'rolesVersion' => AccessFixtures::rolesVersion($this->staffTarget), 'reason' => 'Night shift lead'], $locale);
        $response->assertForbidden();
        expect($response->json('message'))->toBe(revokedRequesterWords(REVOKED_REQUESTER_GRANT_WORDS, $locale), "{$locale}: {$response->getContent()}");
    }

    expect(StaffApproval::query()->count())->toBe(0)
        ->and(revokedRequesterAuditCounts())->toBe($audits)
        ->and(AccessFixtures::notices($this->approver, 'security.admin_grant_requested'))->toBe(0)
        ->and(revokedRequesterCodes($this->staffTarget))->toBe(['OPS'])
        ->and(revokedRequesterAdmRows($this->staffTarget))->toBe(0);
});

it('refuses the same at the Action, before any write, for each request opener (the reset one already did)', function (): void {
    $manager = revokedRequesterManager(withReset: true);
    $ask = app(RequestStaffApproval::class);

    $phoneThrown = revokedRequesterThrown(fn () => $ask->phoneChange(revokedRequesterFresh($manager), $this->adminTarget, '01922222222', 'Lost SIM'));
    $grantThrown = revokedRequesterThrown(fn () => app(SetStaffRoles::class)->handle(revokedRequesterFresh($manager), $this->staffTarget, ['ADM', 'OPS'],
        AccessFixtures::rolesVersion($this->staffTarget), 'Night shift lead'));
    $resetThrown = revokedRequesterThrown(fn () => $ask->secondStepReset(revokedRequesterFresh($manager), $this->adminTarget, 'Lost phone'));

    expect($phoneThrown)->toBeInstanceOf(AuthorizationException::class)
        ->and($phoneThrown?->getMessage())->toBeIn([revokedRequesterWords(REVOKED_REQUESTER_PHONE_WORDS, 'en'), revokedRequesterWords(REVOKED_REQUESTER_PHONE_WORDS, 'bn')])
        ->and($grantThrown)->toBeInstanceOf(AuthorizationException::class)
        ->and($grantThrown?->getMessage())->toBeIn([revokedRequesterWords(REVOKED_REQUESTER_GRANT_WORDS, 'en'), revokedRequesterWords(REVOKED_REQUESTER_GRANT_WORDS, 'bn')])
        ->and($resetThrown)->toBeInstanceOf(AuthorizationException::class)
        ->and($resetThrown?->getMessage())->toBeIn([revokedRequesterWords(REVOKED_REQUESTER_RESET_WORDS, 'en'), revokedRequesterWords(REVOKED_REQUESTER_RESET_WORDS, 'bn')])
        ->and(StaffApproval::query()->count())->toBe(0)
        ->and(revokedRequesterCodes($this->staffTarget))->toBe(['OPS']);
});

it('pin: an active admin still opens a phone change request and a role grant request', function (): void {
    $phone = revokedRequesterAskPhone($this, $this->adminTarget);
    $grant = revokedRequesterAskGrant($this, $this->staffTarget);

    expect($phone->requested_by)->toBe($this->requester->id)
        ->and($grant->requested_by)->toBe($this->requester->id)
        ->and($grant->role_codes)->toBe(['ADM', 'OPS'])
        ->and(StaffApproval::query()->where('status', 'pending')->count())->toBe(2)
        ->and(revokedRequesterFresh($this->adminTarget)->phone_enc)->toBe(REVOKED_REQUESTER_OLD)
        ->and(revokedRequesterCodes($this->staffTarget))->toBe(['OPS']);
});
