<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\Moves\CheckSupportNumberMove;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Foundation\Actions\RevokeRole;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;

// Security review of 22 Dec 2026 (plan-WP-08 decision 37, O4): two people move an account, so at the moment of the approval
// BOTH must still be allowed to. The approval asked of the checker only that the account was active: a check made by
// somebody whose role, or the key of whose role, was taken away since still counted.

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->checker = AccessFixtures::staff(['OPS'], 'Ops Checker');
    // An admin approves: the key taken from OPS is not taken from this person.
    $this->approver = AccessFixtures::staff(['ADM'], 'Admin Approver');
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** A support move the checker has checked. @return array{0: User, 1: PhoneChangeRequest, 2: string, 3: string} */
function checkerMove(): array
{
    [$user] = PeopleFixtures::patient();
    $new = FlowsFixtures::phone();
    $request = MoveFixtures::request($user, $new);
    app(CheckSupportNumberMove::class)->handle(test()->checker, $request->id, 'Video call at noon', 'Checked');

    return [$user, $request->refresh(), (string) $user->phone_enc, $new];
}

it('sends the request back when the checker may no longer decide, and moves nothing', function (string $how, string $reason): void {
    [$user, $request, $old, $new] = checkerMove();
    match ($how) {
        'role revoked' => app(RevokeRole::class)->handle($this->checker, 'OPS'),
        'key taken from the role' => DB::table('role_permissions')
            ->whereIn('role_id', DB::table('roles')->where('code', 'OPS')->select('id'))
            ->whereIn('permission_id', DB::table('permissions')->where('key', 'accounts.phone_move.approve')->select('id'))->delete(),
        'locked' => app(LockAccount::class)->handle($this->approver, $this->checker->id, 'Left the company today'),
    };
    AccessFixtures::signIn($this->approver);

    $this->postJson("/admin/phone-moves/{$request->id}/approve", ['reason' => 'All in order'])->assertStatus(409)->assertJsonPath('code', 'phone_move_check_again');

    $request->refresh();
    $audit = AccessFixtures::audits('phone_move.sent_back');
    expect($request->status)->toBe('pending')
        ->and($request->checked_by)->toBeNull()
        ->and($request->check_note)->toBeNull()
        ->and($request->approved_by)->toBeNull()
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->reason)->toBe($reason)
        ->and($user->refresh()->phone_enc)->toBe($old)
        ->and(AccessFixtures::texts($old, 'accounts.phone_move_old_number'))->toBe([]);

    // Two people who may decide can still finish it.
    app(CheckSupportNumberMove::class)->handle($this->approver, $request->id, 'Checked again on a call', 'Checked again');
    AccessFixtures::signIn(AccessFixtures::staff(['ADM'], 'Admin Third'));
    $this->postJson("/admin/phone-moves/{$request->id}/approve", ['reason' => 'All in order'])->assertStatus(303);
    expect($user->refresh()->phone_enc)->toBe($new);
})->with([
    'role revoked' => ['role revoked', 'the checker may no longer decide a number move'],
    'key taken from the role' => ['key taken from the role', 'the checker may no longer decide a number move'],
    'locked' => ['locked', 'the checker is no longer active'],
]);

it('lets the check stand when the checker lost one role and holds the key by another', function (): void {
    $this->checker = FactorsFixtures::user(['OPS', 'ADM']);
    AccessFixtures::profile($this->checker, 'Both Roles');
    [$user, $request, , $new] = checkerMove();
    app(RevokeRole::class)->handle($this->checker, 'OPS');
    AccessFixtures::signIn($this->approver);

    $this->postJson("/admin/phone-moves/{$request->id}/approve", ['reason' => 'All in order'])->assertStatus(303);

    expect($user->refresh()->phone_enc)->toBe($new);
});
