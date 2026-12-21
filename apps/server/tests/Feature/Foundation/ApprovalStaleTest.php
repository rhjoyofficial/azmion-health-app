<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Models\User;
use App\Modules\Foundation\Models\StaffApproval;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;

/*
 * Two follow-ups of the owner's decision A (independent review, 21 Dec 2026).
 * (a) The words of admin_access.problem.approval_stale said "This account is no longer an admin", which decision A made
 *     false (a former admin still needs the second admin). The answer now comes when what was approved no longer
 *     matches the account: a role set changed since the request (decision B's version check) or an ADM grant row gone.
 * (b) The guard that stays in StaffApprovals::spend(): when the target's ADM grant row is deleted outside the app (raw
 *     SQL; the app never deletes a grant row), approving the phone change answers 409 approval_stale, the number stays,
 *     and the request stays pending.
 */

const APPROVAL_STALE_OLD = '+8801711111111';

const APPROVAL_STALE_NEW = '+8801922222222';

it('words approval_stale truthfully in both languages: no "no longer an admin", the roles changed since the request', function (): void {
    $en = trans('admin_access.problem.approval_stale', [], 'en');
    $bn = trans('admin_access.problem.approval_stale', [], 'bn');

    expect($en)->not->toBe('admin_access.problem.approval_stale')
        ->and($bn)->not->toBe('admin_access.problem.approval_stale')
        ->and($bn)->not->toBe($en)
        ->and($en)->not->toContain('no longer an admin')
        ->and($bn)->not->toContain('আর অ্যাডমিন নয়')
        ->and($en)->toContain('roles')
        ->and($bn)->toContain('দায়িত্ব');
});

it('answers 409 approval_stale when the target\'s ADM grant row was deleted outside the app: the number stays, the request stays pending', function (): void {
    AccessFixtures::boot();
    $requester = AccessFixtures::staff(['ADM'], 'First Admin');
    $approver = AccessFixtures::staff(['ADM'], 'Second Admin');
    $target = AccessFixtures::staff(['ADM', 'OPS'], 'Target Admin');
    $target->forceFill(['phone_enc' => APPROVAL_STALE_OLD, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, APPROVAL_STALE_OLD)])->save();
    AccessFixtures::signIn($requester);
    $this->postJson("/admin/staff/{$target->id}/phone", ['phone' => '01922222222', 'phoneAgain' => '01922222222', 'reason' => 'Lost SIM'])
        ->assertStatus(303);
    $approval = StaffApproval::query()->where('status', 'pending')->sole();

    DB::statement("DELETE FROM user_roles USING roles WHERE roles.id = user_roles.role_id AND roles.code = 'ADM' AND user_roles.user_id = ?", [$target->id]);
    AccessFixtures::signIn($approver);

    $this->postJson("/admin/staff-approvals/{$approval->id}/approve", ['phone' => '01922222222'])
        ->assertStatus(409)->assertJsonPath('code', 'approval_stale');

    expect(User::query()->findOrFail($target->id)->phone_enc)->toBe(APPROVAL_STALE_OLD)
        ->and(StaffApproval::query()->findOrFail($approval->id)->status)->toBe('pending')
        ->and(AccessFixtures::audits('staff.phone_changed'))->toHaveCount(0)
        ->and(AccessFixtures::audits('staff_approval.approved'))->toHaveCount(0)
        ->and(AccessFixtures::texts(APPROVAL_STALE_NEW))->toBe([]);
});
