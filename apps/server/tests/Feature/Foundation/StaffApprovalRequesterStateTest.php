<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Foundation\Models\StaffApproval;
use App\Modules\Foundation\Support\TwoStepRoles;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\SettingsFixtures;

/*
 * WP-09 follow-ups after the merge (21 Dec 2026), item 2: the Waiting approvals page (/admin/staff-approvals) did not
 * show that a request's requester is locked or no longer an admin, so an approver pressed Approve and got a refusal
 * (403, the request left pending: LockedRequesterApprovalTest, RevokedRequesterApprovalTest). The server decides it:
 * each row carries `requesterInactive` (true when StaffApprovals::isActiveAdmin of the requester is false: the account
 * is locked, or holds no active ADM grant), and on such a row `approveUrl` is null (the Approve action is closed) while
 * `refuseUrl` stays. One query answers it for the whole page (no N+1). The account's own page shows the same rows
 * (StaffApprovalController::rows), so its card says the same.
 *
 * Admins A (locks, takes ADM away) and B (views and decides); C1 stays an active admin, C2 is locked after asking, C3
 * loses ADM after asking; T1..T3 staff members (OPS) for whom each Ci asks ADM (the owner's decision B: it waits).
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = AccessFixtures::staff(['ADM'], 'Admin A');
    $this->approver = AccessFixtures::staff(['ADM'], 'Admin B');
});

/**
 * Admin $requester asks ADM for a new staff member through the roles route (it waits for a second admin).
 *
 * @return array{0: User, 1: StaffApproval} the staff member and the pending request
 */
function requesterStateAsk(mixed $test, User $requester, string $name): array
{
    $target = AccessFixtures::staff(['OPS'], $name);
    AccessFixtures::signIn($requester);
    $test->putJson("/admin/staff/{$target->id}/roles", [
        'roles' => ['ADM', 'OPS'], 'rolesVersion' => AccessFixtures::rolesVersion($target), 'reason' => 'Night shift lead',
    ])->assertStatus(303);

    return [$target, StaffApproval::query()->where('target_user_id', $target->id)->where('status', 'pending')->sole()];
}

/** Admin A locks $user through the real lock route. */
function requesterStateLock(mixed $test, User $user): void
{
    AccessFixtures::signIn($test->admin);
    $test->postJson("/admin/staff/{$user->id}/lock", ['reason' => 'Session looks stolen'])->assertStatus(303);
    expect(User::query()->findOrFail($user->id)->status)->toBe('locked');
}

/** Admin A takes ADM from $user through the roles route (decision 37), leaving OPS; the account stays active. */
function requesterStateRemoveAdm(mixed $test, User $user): void
{
    AccessFixtures::signIn($test->admin);
    $test->putJson("/admin/staff/{$user->id}/roles", [
        'roles' => ['OPS'], 'rolesVersion' => AccessFixtures::rolesVersion($user), 'reason' => 'Moves to operations',
    ])->assertStatus(303);
    expect(app(TwoStepRoles::class)->activeCodes($user->id))->toBe(['OPS'])
        ->and(User::query()->findOrFail($user->id)->status)->toBe('active');
}

/** @return array<string, mixed> the props of the Inertia page at $url */
function requesterStateProps(mixed $test, string $url, string $component): array
{
    $response = $test->withHeaders(SettingsFixtures::inertia())->get($url);
    $response->assertOk();
    expect($response->json('component'))->toBe($component);
    $test->flushHeaders();

    return $response->json('props');
}

/**
 * The rows of the Waiting approvals page as admin B sees them, by request id.
 *
 * @return array<string, array<string, mixed>>
 */
function requesterStateRows(mixed $test, string $query = ''): array
{
    AccessFixtures::signIn($test->approver);
    /** @var list<array<string, mixed>> $rows */
    $rows = requesterStateProps($test, "/admin/staff-approvals{$query}", 'admin/staff/approvals')['approvals']['data'];

    return collect($rows)->keyBy('approvalId')->all();
}

/** @return array<string, mixed> what a row of $approval says about its requester and the buttons it offers */
function requesterStateClosed(StaffApproval $approval): array
{
    $base = url("/admin/staff-approvals/{$approval->id}");

    return ['requesterInactive' => true, 'approveUrl' => null, 'refuseUrl' => "{$base}/refuse", 'cancelUrl' => null, 'isMine' => false];
}

/** @return array<string, mixed> */
function requesterStateOpen(StaffApproval $approval): array
{
    $base = url("/admin/staff-approvals/{$approval->id}");

    return ['requesterInactive' => false, 'approveUrl' => "{$base}/approve", 'refuseUrl' => "{$base}/refuse", 'cancelUrl' => null, 'isMine' => false];
}

it('closes Approve on the row of a requester locked after asking, says why, and keeps Refuse; the account page says the same', function (): void {
    $requester = AccessFixtures::staff(['ADM'], 'Admin C2');
    [$target, $approval] = requesterStateAsk($this, $requester, 'Staff T2');
    requesterStateLock($this, $requester);

    $rows = requesterStateRows($this);
    $show = requesterStateProps($this, "/admin/staff/{$target->id}", 'admin/staff/show');

    expect($rows)->toHaveCount(1)
        ->and($rows[$approval->id])->toMatchArray(requesterStateClosed($approval))
        ->and($show['approvals'])->toHaveCount(1)
        ->and($show['approvals'][0])->toMatchArray(requesterStateClosed($approval));
});

it('closes Approve on the row of a requester whose ADM was taken after asking, says why, and keeps Refuse', function (): void {
    $requester = AccessFixtures::staff(['ADM'], 'Admin C3');
    [, $approval] = requesterStateAsk($this, $requester, 'Staff T3');
    requesterStateRemoveAdm($this, $requester);

    $rows = requesterStateRows($this);

    expect($rows)->toHaveCount(1)
        ->and($rows[$approval->id])->toMatchArray(requesterStateClosed($approval));
});

it('keeps Approve open on the row of a requester who is still an active admin', function (): void {
    $requester = AccessFixtures::staff(['ADM'], 'Admin C1');
    [$target, $approval] = requesterStateAsk($this, $requester, 'Staff T1');

    $rows = requesterStateRows($this);
    $show = requesterStateProps($this, "/admin/staff/{$target->id}", 'admin/staff/show');

    expect($rows)->toHaveCount(1)
        ->and($rows[$approval->id])->toMatchArray(requesterStateOpen($approval))
        ->and($show['approvals'][0])->toMatchArray(requesterStateOpen($approval));
});

it('answers every row of the page right with a fixed number of queries, whatever the count of rows and requesters', function (): void {
    $active = AccessFixtures::staff(['ADM'], 'Admin C1');
    $locked = AccessFixtures::staff(['ADM'], 'Admin C2');
    $former = AccessFixtures::staff(['ADM'], 'Admin C3');
    $other = AccessFixtures::staff(['ADM'], 'Admin C4');
    [, $fromActive] = requesterStateAsk($this, $active, 'Staff T1');
    [, $fromLocked] = requesterStateAsk($this, $locked, 'Staff T2');
    [, $fromFormer] = requesterStateAsk($this, $former, 'Staff T3');
    [, $fromOther] = requesterStateAsk($this, $other, 'Staff T4');
    requesterStateLock($this, $locked);
    requesterStateRemoveAdm($this, $former);

    $rows = requesterStateRows($this);
    $count = function (int $limit): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        requesterStateRows($this, "?limit={$limit}");
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    // The first visit also fills the permission cache: warm it, then compare.
    $count(1);

    expect($rows)->toHaveCount(4)
        ->and($rows[$fromActive->id])->toMatchArray(requesterStateOpen($fromActive))
        ->and($rows[$fromOther->id])->toMatchArray(requesterStateOpen($fromOther))
        ->and($rows[$fromLocked->id])->toMatchArray(requesterStateClosed($fromLocked))
        ->and($rows[$fromFormer->id])->toMatchArray(requesterStateClosed($fromFormer))
        ->and($count(1))->toBe($count(4));
});
