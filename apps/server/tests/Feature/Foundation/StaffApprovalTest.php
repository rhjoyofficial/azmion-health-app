<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Foundation\Actions\ChangeStaffPhone;
use App\Modules\Foundation\Actions\DecideStaffApproval;
use App\Modules\Foundation\Actions\ResetSecondStep;
use App\Modules\Foundation\Http\Requests\Admin\ChangeStaffPhoneRequest;
use App\Modules\Foundation\Http\Requests\Admin\ResetSecondStepRequest;
use App\Modules\Foundation\Models\StaffApproval;
use App\Modules\Foundation\Support\SecondAdminApproval;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\SettingsFixtures;

/*
 * WP-09 security review 19 Dec (departure FIX-1): the second admin approval of a change to an ADMIN account is real.
 * The approver id a request used to name is gone: the named admin never consented, so one admin could change another
 * admin's number (and so take the account over) or reset their second step alone. Now the first admin's request only
 * writes a pending staff_approvals row and changes nothing; a second admin, from their own session with their own fresh
 * step-up, approves (the change runs in the same transaction, re-checked) or refuses; the requester may cancel. Never
 * the requester and never the account itself decide. A request lives auth.staff_approval_minutes (default 60).
 */

const STAFF_APPROVAL_OLD = '+8801711111111';

const STAFF_APPROVAL_NEW = '+8801922222222';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->requester = AccessFixtures::staff(['ADM'], 'First Admin');
    $this->approver = AccessFixtures::staff(['ADM'], 'Second Admin');
    $this->target = AccessFixtures::staff(['ADM'], 'Target Admin');
    $this->target->forceFill(['phone_enc' => STAFF_APPROVAL_OLD, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, STAFF_APPROVAL_OLD)])->save();
    AccessFixtures::signIn($this->requester);
});

/** Posts the phone change of the target as the signed-in admin, as the page does. */
function staffApprovalAskPhone(mixed $test, User $target, array $extra = []): mixed
{
    return $test->postJson("/admin/staff/{$target->id}/phone", ['phone' => '01922222222', 'phoneAgain' => '01922222222', 'reason' => 'Lost SIM'] + $extra);
}

function staffApprovalOpen(): StaffApproval
{
    return StaffApproval::query()->where('status', 'pending')->sole();
}

function staffApprovalPhone(User $user): ?string
{
    return User::query()->findOrFail($user->id)->phone_enc;
}

it('only writes a pending request for an admin account: the number does not change, the other admins are told', function (): void {
    staffApprovalAskPhone($this, $this->target)->assertStatus(303)->assertSessionHas('inertia.flash_data.toast');

    $approval = staffApprovalOpen();
    expect(staffApprovalPhone($this->target))->toBe(STAFF_APPROVAL_OLD)
        ->and($approval->action)->toBe('staff_phone_change')
        ->and($approval->requested_by)->toBe($this->requester->id)
        ->and($approval->target_user_id)->toBe($this->target->id)
        ->and($approval->new_phone_enc)->toBe(STAFF_APPROVAL_NEW)
        ->and($approval->payload_hash)->toBe(BlindIndex::of(BlindIndex::PHONE, STAFF_APPROVAL_NEW))
        ->and($approval->expires_at->equalTo($this->clock->now()->addMinutes(60)))->toBeTrue()
        ->and(AccessFixtures::audits('staff_approval.requested'))->toHaveCount(1)
        ->and(AccessFixtures::audits('staff.phone_changed'))->toHaveCount(0)
        ->and(AccessFixtures::notices($this->approver, 'security.staff_approval_requested'))->toBe(1)
        ->and(AccessFixtures::notices($this->target, 'security.staff_approval_requested'))->toBe(1)
        ->and(AccessFixtures::notices($this->requester, 'security.staff_approval_requested'))->toBe(0)
        ->and(AccessFixtures::texts(STAFF_APPROVAL_NEW))->toBe([]);
});

it('never takes an approver from the request: naming a colleague changes nothing (the takeover of the review)', function (): void {
    staffApprovalAskPhone($this, $this->target, ['approverId' => $this->approver->id])->assertStatus(303);
    $this->postJson("/admin/staff/{$this->target->id}/reset-second-step", ['reason' => 'Lost phone', 'approverId' => $this->approver->id])
        ->assertStatus(303);

    expect(staffApprovalPhone($this->target))->toBe(STAFF_APPROVAL_OLD)
        ->and(User::query()->findOrFail($this->target->id)->pin_hash)->not->toBeNull()
        ->and(StaffApproval::query()->where('status', 'pending')->pluck('action')->sort()->values()->all())->toBe(['second_step_reset', 'staff_phone_change'])
        ->and(array_keys((new ChangeStaffPhoneRequest)->rules()))->not->toContain('approverId')
        ->and(array_keys((new ResetSecondStepRequest)->rules()))->not->toContain('approverId');
});

it('makes the change when a second admin approves from their own session, with the approver as the real actor', function (): void {
    staffApprovalAskPhone($this, $this->target)->assertStatus(303);
    $approval = staffApprovalOpen();

    AccessFixtures::signIn($this->approver);
    $this->postJson("/admin/staff-approvals/{$approval->id}/approve", ['phone' => '01922-222222'])->assertStatus(303);

    $after = StaffApproval::query()->findOrFail($approval->id);
    $approved = AccessFixtures::audits('staff_approval.approved');
    $reset = AccessFixtures::audits('two_factor.reset_by_admin');
    expect(staffApprovalPhone($this->target))->toBe(STAFF_APPROVAL_NEW)
        ->and($after->status)->toBe('approved')
        ->and($after->decided_by)->toBe($this->approver->id)
        ->and($approved)->toHaveCount(1)
        ->and($approved[0]->actor_user_id)->toBe($this->approver->id)
        ->and(json_decode((string) $reset[0]->after, true)['approved_by_id'])->toBe($this->approver->id)
        ->and(DB::table('user_two_factor')->where('user_id', $this->target->id)->value('enrol_opened_by'))->toBe($this->requester->id)
        ->and(AccessFixtures::texts(STAFF_APPROVAL_NEW))->toHaveCount(1);
});

it('resets an admin second step only once a second admin approves', function (): void {
    $this->postJson("/admin/staff/{$this->target->id}/reset-second-step", ['reason' => 'Lost phone'])->assertStatus(303);
    $approval = staffApprovalOpen();
    expect(User::query()->findOrFail($this->target->id)->pin_hash)->not->toBeNull()
        ->and($approval->action)->toBe('second_step_reset');

    AccessFixtures::signIn($this->approver);
    $this->postJson("/admin/staff-approvals/{$approval->id}/approve")->assertStatus(303);

    expect(User::query()->findOrFail($this->target->id)->pin_hash)->toBeNull()
        ->and(StaffApproval::query()->findOrFail($approval->id)->status)->toBe('approved');
});

it('changes a non-admin account at once, with no request', function (): void {
    $ops = AccessFixtures::staff(['OPS'], 'Ops Staff');
    $ops->forceFill(['phone_enc' => '+8801733333333', 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, '+8801733333333')])->save();

    staffApprovalAskPhone($this, $ops)->assertStatus(303);

    expect(staffApprovalPhone($ops))->toBe(STAFF_APPROVAL_NEW)
        ->and(StaffApproval::query()->count())->toBe(0);
});

it('refuses the requester, the account itself, a login without the permission and a stale step-up as approvers', function (): void {
    staffApprovalAskPhone($this, $this->target)->assertStatus(303);
    $url = '/admin/staff-approvals/'.staffApprovalOpen()->id.'/approve';

    $this->postJson($url)->assertForbidden()->assertJsonPath('code', 'cannot_approve_own_request');
    AccessFixtures::signIn($this->target);
    $this->postJson($url)->assertForbidden()->assertJsonPath('code', 'cannot_approve_own_account');
    AccessFixtures::signIn(AccessFixtures::staff(['OPS'], 'Ops Staff'));
    $this->postJson($url)->assertForbidden();
    AccessFixtures::signIn($this->approver, stepUp: false);
    $this->postJson($url)->assertForbidden()->assertJsonPath('code', 'step_up_required');

    expect(staffApprovalPhone($this->target))->toBe(STAFF_APPROVAL_OLD)
        ->and(staffApprovalOpen()->status)->toBe('pending');
});

it('never approves an expired request: it is closed as expired, with its audit row', function (): void {
    staffApprovalAskPhone($this, $this->target)->assertStatus(303);
    $approval = staffApprovalOpen();
    $this->clock->advance('61 minutes');

    AccessFixtures::signIn($this->approver);
    $this->postJson("/admin/staff-approvals/{$approval->id}/approve")->assertStatus(409)->assertJsonPath('code', 'approval_expired');

    expect(StaffApproval::query()->findOrFail($approval->id)->status)->toBe('expired')
        ->and(AccessFixtures::audits('staff_approval.expired'))->toHaveCount(1)
        ->and(staffApprovalPhone($this->target))->toBe(STAFF_APPROVAL_OLD);
});

it('reads the life of a request from the setting auth.staff_approval_minutes', function (): void {
    app(SettingsService::class)->asSystem()->set('auth.staff_approval_minutes', 15, SettingScope::global(), 'Shorter window');

    staffApprovalAskPhone($this, $this->target)->assertStatus(303);

    expect(staffApprovalOpen()->expires_at->equalTo($this->clock->now()->addMinutes(15)))->toBeTrue();
});

it('keeps one open request per account and change, and lets a new one in once the old has expired', function (): void {
    staffApprovalAskPhone($this, $this->target)->assertStatus(303);
    staffApprovalAskPhone($this, $this->target)->assertStatus(409)->assertJsonPath('code', 'approval_pending');

    $this->clock->advance('61 minutes');
    AccessFixtures::signIn($this->requester);
    staffApprovalAskPhone($this, $this->target)->assertStatus(303);

    expect(StaffApproval::query()->orderBy('created_at')->pluck('status')->all())->toBe(['expired', 'pending']);
});

it('lets the second admin refuse: nothing changes, the requester is told', function (): void {
    staffApprovalAskPhone($this, $this->target)->assertStatus(303);
    $approval = staffApprovalOpen();

    AccessFixtures::signIn($this->approver);
    $this->postJson("/admin/staff-approvals/{$approval->id}/refuse")->assertStatus(303);
    $this->postJson("/admin/staff-approvals/{$approval->id}/approve")->assertStatus(409)->assertJsonPath('code', 'approval_not_open');

    $after = StaffApproval::query()->findOrFail($approval->id);
    expect($after->status)->toBe('refused')
        ->and($after->decided_by)->toBe($this->approver->id)
        ->and(staffApprovalPhone($this->target))->toBe(STAFF_APPROVAL_OLD)
        ->and(AccessFixtures::audits('staff_approval.refused'))->toHaveCount(1)
        ->and(AccessFixtures::notices($this->requester, 'security.staff_approval_refused'))->toBe(1);
});

it('lets only the requester cancel', function (): void {
    staffApprovalAskPhone($this, $this->target)->assertStatus(303);
    $approval = staffApprovalOpen();

    AccessFixtures::signIn($this->approver);
    $this->postJson("/admin/staff-approvals/{$approval->id}/cancel")->assertForbidden()->assertJsonPath('code', 'not_your_request');
    AccessFixtures::signIn($this->requester, stepUp: false);
    $this->postJson("/admin/staff-approvals/{$approval->id}/cancel")->assertStatus(303);

    expect(StaffApproval::query()->findOrFail($approval->id)->status)->toBe('cancelled')
        ->and(AccessFixtures::audits('staff_approval.cancelled'))->toHaveCount(1);
});

it('refuses the approval while the number is taken: nothing changes and the same request runs once the number is free', function (): void {
    staffApprovalAskPhone($this, $this->target)->assertStatus(303);
    $approval = staffApprovalOpen();
    $holder = AccessFixtures::staff(['FIN'], 'Holder');
    $holder->forceFill(['phone_enc' => STAFF_APPROVAL_NEW, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, STAFF_APPROVAL_NEW)])->save();

    AccessFixtures::signIn($this->approver);
    $this->postJson("/admin/staff-approvals/{$approval->id}/approve", ['phone' => '01922222222'])->assertStatus(409)->assertJsonPath('code', 'phone_in_use');
    expect(staffApprovalPhone($this->target))->toBe(STAFF_APPROVAL_OLD)
        ->and(StaffApproval::query()->findOrFail($approval->id)->status)->toBe('pending')
        ->and(AccessFixtures::audits('staff.phone_changed'))->toHaveCount(0);

    DB::table('users')->where('id', $holder->id)->update(['phone_enc' => null, 'phone_hash' => null]);
    $this->postJson("/admin/staff-approvals/{$approval->id}/approve", ['phone' => '01922222222'])->assertStatus(303);

    expect(staffApprovalPhone($this->target))->toBe(STAFF_APPROVAL_NEW)
        ->and(StaffApproval::query()->findOrFail($approval->id)->status)->toBe('approved')
        ->and(StaffApproval::query()->findOrFail($approval->id)->decided_by)->toBe($this->approver->id)
        ->and(AccessFixtures::audits('staff.phone_changed'))->toHaveCount(1);
});

it('refuses at the Action a consent that is not a live request for that exact change', function (): void {
    staffApprovalAskPhone($this, $this->target)->assertStatus(303);
    $approval = staffApprovalOpen();
    AccessFixtures::signIn($this->approver);
    $change = fn (string $phone, SecondAdminApproval $consent) => app(ChangeStaffPhone::class)
        ->handle($this->requester, $this->target, $phone, 'Lost SIM', $consent);

    // Another number than the one asked for, a made-up request, a consent of another kind, the requester as approver.
    expect(AccessFixtures::problem(fn () => $change('01933333333', new SecondAdminApproval($approval->id, $this->approver, 'staff_phone_change'))))->toBe('approval_not_open')
        ->and(AccessFixtures::problem(fn () => $change('01922222222', new SecondAdminApproval((string) Str::uuid7(), $this->approver, 'staff_phone_change'))))->toBe('approval_not_open')
        ->and(AccessFixtures::problem(fn () => $change('01922222222', new SecondAdminApproval($approval->id, $this->approver, 'second_step_reset'))))->toBe('approver_required')
        ->and(AccessFixtures::problem(fn () => $change('01922222222', new SecondAdminApproval($approval->id, $this->requester, 'staff_phone_change'))))->toBe('approver_required')
        ->and(fn () => app(ResetSecondStep::class)->handle($this->requester, $this->target, 'Lost phone',
            new SecondAdminApproval($approval->id, $this->approver, 'staff_phone_change')))->toThrow(AuthorizationException::class)
        ->and(fn () => app(ResetSecondStep::class)->handle($this->requester, $this->target, 'Lost phone'))->toThrow(AuthorizationException::class)
        ->and(staffApprovalPhone($this->target))->toBe(STAFF_APPROVAL_OLD)
        ->and(StaffApproval::query()->findOrFail($approval->id)->status)->toBe('pending');
});

it('lets the database refuse a self decision, a change of a decided request and a delete', function (): void {
    staffApprovalAskPhone($this, $this->target)->assertStatus(303);
    $approval = staffApprovalOpen();
    $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
    $refused = function (Closure $sql): string {
        try {
            DB::transaction($sql);
        } catch (QueryException $e) {
            return $e->getMessage();
        }

        return 'written';
    };

    expect($refused(fn () => DB::table('staff_approvals')->where('id', $approval->id)
        ->update(['status' => 'approved', 'decided_by' => $this->requester->id, 'decided_at' => $now])))->toContain('staff_approvals_decision_check')
        ->and($refused(fn () => DB::table('staff_approvals')->where('id', $approval->id)
            ->update(['status' => 'approved', 'decided_by' => $this->target->id, 'decided_at' => $now])))->toContain('staff_approvals_decision_check')
        ->and($refused(fn () => DB::table('staff_approvals')->where('id', $approval->id)->update(['reason' => 'Other'])))->toContain('staff_approvals_guard');

    DB::table('staff_approvals')->where('id', $approval->id)->update(['status' => 'refused', 'decided_by' => $this->approver->id, 'decided_at' => $now]);
    expect($refused(fn () => DB::table('staff_approvals')->where('id', $approval->id)->update(['status' => 'pending', 'decided_by' => null, 'decided_at' => null])))
        ->toContain('staff_approvals_guard')
        ->and($refused(fn () => DB::table('staff_approvals')->where('id', $approval->id)->delete()))->toContain('staff_approvals_guard');
});

it('lists the open requests for admins and shows them on the account, with the buttons each admin may use', function (): void {
    staffApprovalAskPhone($this, $this->target)->assertStatus(303);
    $approval = staffApprovalOpen();
    $base = url("/admin/staff-approvals/{$approval->id}");

    $mine = adminStaffApprovalProps($this, '/admin/staff-approvals', 'admin/staff/approvals')['approvals']['data'];
    AccessFixtures::signIn($this->approver);
    $theirs = adminStaffApprovalProps($this, '/admin/staff-approvals', 'admin/staff/approvals')['approvals']['data'];
    $show = adminStaffApprovalProps($this, "/admin/staff/{$this->target->id}", 'admin/staff/show');

    expect($mine)->toHaveCount(1)
        ->and($mine[0])->toMatchArray(['approvalId' => $approval->id, 'action' => 'staff_phone_change', 'targetName' => 'Target Admin',
            'requestedByName' => 'First Admin', 'newPhoneMasked' => '*******222', 'isMine' => true,
            'approveUrl' => null, 'refuseUrl' => null, 'cancelUrl' => "{$base}/cancel"])
        ->and($theirs[0])->toMatchArray(['isMine' => false, 'approveUrl' => "{$base}/approve", 'refuseUrl' => "{$base}/refuse", 'cancelUrl' => null])
        ->and($show)->not->toHaveKey('approverOptions')
        ->and($show['needsApprover'])->toBeTrue()
        ->and(collect($show['approvals'])->pluck('approvalId')->all())->toBe([$approval->id])
        ->and((string) json_encode($mine))->not->toContain('1922222222');
});

/** @return array<string, mixed> */
function adminStaffApprovalProps(mixed $test, string $url, string $component): array
{
    $response = $test->withHeaders(SettingsFixtures::inertia())->get($url);
    $response->assertOk();
    expect($response->json('component'))->toBe($component);
    $test->flushHeaders();

    return $response->json('props');
}

it('lets an approval run through the Action as well: the consent of a second admin spends the request once', function (): void {
    staffApprovalAskPhone($this, $this->target)->assertStatus(303);
    $approval = staffApprovalOpen();
    AccessFixtures::signIn($this->approver);

    app(DecideStaffApproval::class)->approve($this->approver, $approval, '01922222222');

    expect(staffApprovalPhone($this->target))->toBe(STAFF_APPROVAL_NEW)
        ->and(AccessFixtures::problem(fn () => app(DecideStaffApproval::class)->approve($this->approver, $approval->refresh(), '01922222222')))->toBe('approval_not_open');
});
