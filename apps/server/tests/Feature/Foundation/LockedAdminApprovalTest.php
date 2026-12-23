<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Models\User;
use App\Modules\Foundation\Actions\ChangeStaffPhone;
use App\Modules\Foundation\Actions\DecideStaffApproval;
use App\Modules\Foundation\Actions\RequestStaffApproval;
use App\Modules\Foundation\Actions\ResetSecondStep;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\Models\StaffApproval;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AccessFixtures;
use Tests\Support\SettingsFixtures;

/*
 * WP-09 verifier round 1, finding R1-H1: a locked admin target escaped the second admin approval. "Is the target an
 * admin" was asked as "holds an active ADM grant AND the account is active", so admin A could lock admin B, change B's
 * number alone (no staff_approvals row, no second admin), unlock B and take the account over. Decision 54 says "a second
 * ADM approves when the target holds ADM": the target question is "holds an active (not revoked) ADM grant", whatever
 * the account status. The actor and the approver stay "an active account that holds ADM": a locked admin never asks
 * and never approves.
 *
 * Cases 1 and 2 lock the target by writing users.status, so a live device row of the target can prove that nothing was
 * signed out; case 3 is the verifier's own path through the real lock and unlock routes.
 */

const LOCKED_ADMIN_OLD = '+8801711111111';

const LOCKED_ADMIN_NEW = '+8801922222222';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->requester = AccessFixtures::staff(['ADM'], 'First Admin');
    $this->approver = AccessFixtures::staff(['ADM'], 'Second Admin');
    $this->target = AccessFixtures::staff(['ADM'], 'Target Admin');
    $this->target->forceFill(['phone_enc' => LOCKED_ADMIN_OLD, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, LOCKED_ADMIN_OLD)])->save();
    AccessFixtures::signIn($this->requester);
});

/** The account status written straight, as a lock leaves it, without the lock's own sign-out. */
function lockedAdminSetStatus(User $user, string $status): void
{
    DB::table('users')->where('id', $user->id)->update(['status' => $status, 'closed_at' => $status === 'closed' ? now() : null]);
}

function lockedAdminFresh(User $user): User
{
    return User::query()->findOrFail($user->id);
}

/**
 * The toast a staff write flashed (either language): the page tells the admin what happened.
 *
 * @param  TestResponse<Response>  $response
 */
function lockedAdminAssertToast(TestResponse $response, string $key): void
{
    $response->assertSessionHas('inertia.flash_data.toast.message', fn (mixed $message): bool => in_array($message, [trans($key, [], 'en'), trans($key, [], 'bn')], true));
}

/** @return array<string, mixed> the props of an admin page, as the browser gets them */
function lockedAdminProps(mixed $test, string $url, string $component): array
{
    $response = $test->withHeaders(SettingsFixtures::inertia())->get($url);
    $response->assertOk();
    expect($response->json('component'))->toBe($component);
    $test->flushHeaders();

    return $response->json('props');
}

/** Nothing on the target changed: the number, the PIN, no enrolment window, the device still signed in, no change audited. */
function lockedAdminUntouched(User $target, DeviceSession $device, string $pinHash): void
{
    $fresh = lockedAdminFresh($target);
    expect($fresh->phone_enc)->toBe(LOCKED_ADMIN_OLD)
        ->and($fresh->pin_hash)->toBe($pinHash)
        ->and(DB::table('user_two_factor')->where('user_id', $target->id)->value('enrol_until'))->toBeNull()
        ->and(DeviceSession::query()->findOrFail($device->id)->revoked_at)->toBeNull()
        ->and(AccessFixtures::audits('staff.phone_changed'))->toHaveCount(0)
        ->and(AccessFixtures::audits('two_factor.reset_by_admin'))->toHaveCount(0)
        ->and(AccessFixtures::texts(LOCKED_ADMIN_NEW))->toBe([]);
}

it('asks a second admin for the phone change of an admin target whose account is not active, and changes nothing', function (string $status): void {
    $device = DeviceSession::factory()->create(['user_id' => $this->target->id, 'app' => 'web', 'platform' => 'web']);
    $pinHash = (string) lockedAdminFresh($this->target)->pin_hash;
    lockedAdminSetStatus($this->target, $status);

    $response = $this->postJson("/admin/staff/{$this->target->id}/phone", ['phone' => '01922222222', 'phoneAgain' => '01922222222', 'reason' => 'Lost SIM']);

    $response->assertStatus(303);
    lockedAdminAssertToast($response, 'admin_access.toast.approval_requested');
    $approval = StaffApproval::query()->where('target_user_id', $this->target->id)->where('status', 'pending')->sole();
    expect($approval->action)->toBe(StaffApproval::PHONE_CHANGE)
        ->and($approval->requested_by)->toBe($this->requester->id)
        ->and($approval->new_phone_enc)->toBe(LOCKED_ADMIN_NEW)
        ->and(AccessFixtures::audits('staff_approval.requested'))->toHaveCount(1)
        ->and(lockedAdminFresh($this->target)->status)->toBe($status);
    lockedAdminUntouched($this->target, $device, $pinHash);
})->with(['locked', 'closed']);

it('refuses at the Action a phone change of a locked admin without a second admin, and opens the request instead', function (): void {
    $device = DeviceSession::factory()->create(['user_id' => $this->target->id, 'app' => 'web', 'platform' => 'web']);
    $pinHash = (string) lockedAdminFresh($this->target)->pin_hash;
    lockedAdminSetStatus($this->target, 'locked');
    $target = lockedAdminFresh($this->target);

    expect(AccessFixtures::problem(fn () => app(ChangeStaffPhone::class)->handle($this->requester, $target, '01922222222', 'Lost SIM')))
        ->toBe('approver_required');
    lockedAdminUntouched($this->target, $device, $pinHash);

    $approval = app(RequestStaffApproval::class)->phoneChange($this->requester, $target, '01922222222', 'Lost SIM');
    expect($approval->status)->toBe('pending')
        ->and($approval->action)->toBe(StaffApproval::PHONE_CHANGE);
    lockedAdminUntouched($this->target, $device, $pinHash);
});

it('asks a second admin for the second step reset of a locked admin target, and resets nothing at once', function (): void {
    $device = DeviceSession::factory()->create(['user_id' => $this->target->id, 'app' => 'web', 'platform' => 'web']);
    $pinHash = (string) lockedAdminFresh($this->target)->pin_hash;
    lockedAdminSetStatus($this->target, 'locked');

    $response = $this->postJson("/admin/staff/{$this->target->id}/reset-second-step", ['reason' => 'Lost phone']);

    $response->assertStatus(303);
    lockedAdminAssertToast($response, 'admin_access.toast.approval_requested');
    $approval = StaffApproval::query()->where('target_user_id', $this->target->id)->where('status', 'pending')->sole();
    expect($approval->action)->toBe(StaffApproval::SECOND_STEP_RESET)
        ->and($approval->requested_by)->toBe($this->requester->id);
    lockedAdminUntouched($this->target, $device, $pinHash);
});

it('refuses at the Action a second step reset of a locked admin without a second admin, and opens the request instead', function (): void {
    $device = DeviceSession::factory()->create(['user_id' => $this->target->id, 'app' => 'web', 'platform' => 'web']);
    $pinHash = (string) lockedAdminFresh($this->target)->pin_hash;
    lockedAdminSetStatus($this->target, 'locked');
    $target = lockedAdminFresh($this->target);

    expect(fn () => app(ResetSecondStep::class)->handle($this->requester, $target, 'Lost phone'))->toThrow(AuthorizationException::class);
    lockedAdminUntouched($this->target, $device, $pinHash);

    $approval = app(RequestStaffApproval::class)->secondStepReset($this->requester, $target, 'Lost phone');
    expect($approval->status)->toBe('pending')
        ->and($approval->action)->toBe(StaffApproval::SECOND_STEP_RESET);
    lockedAdminUntouched($this->target, $device, $pinHash);
});

it('closes the verifier path: lock B, change B\'s number, unlock B leaves the number as it was and only a pending request', function (): void {
    $pinHash = (string) lockedAdminFresh($this->target)->pin_hash;
    $id = $this->target->id;

    $this->postJson("/admin/staff/{$id}/lock", ['reason' => 'Lost phone'])->assertStatus(303);
    expect(lockedAdminFresh($this->target)->status)->toBe('locked');
    $this->postJson("/admin/staff/{$id}/phone", ['phone' => '01922222222', 'phoneAgain' => '01922222222', 'reason' => 'Lost SIM'])->assertStatus(303);
    $this->postJson("/admin/staff/{$id}/unlock", ['reason' => 'Found the phone'])->assertStatus(303);

    $after = lockedAdminFresh($this->target);
    $rows = StaffApproval::query()->where('target_user_id', $id)->get();
    expect($after->status)->toBe('active')
        ->and($after->phone_enc)->toBe(LOCKED_ADMIN_OLD)
        ->and($after->pin_hash)->toBe($pinHash)
        ->and(DB::table('user_two_factor')->where('user_id', $id)->value('enrol_until'))->toBeNull()
        ->and($rows)->toHaveCount(1)
        ->and($rows[0]->status)->toBe('pending')
        ->and($rows[0]->action)->toBe(StaffApproval::PHONE_CHANGE)
        ->and(AccessFixtures::audits('staff.phone_changed'))->toHaveCount(0)
        ->and(AccessFixtures::audits('two_factor.reset_by_admin'))->toHaveCount(0)
        ->and(AccessFixtures::texts(LOCKED_ADMIN_NEW))->toBe([]);
});

it('lets a second admin approve the request of a locked admin target as any other: the change runs then, with that consent', function (): void {
    lockedAdminSetStatus($this->target, 'locked');
    $this->postJson("/admin/staff/{$this->target->id}/phone", ['phone' => '01922222222', 'phoneAgain' => '01922222222', 'reason' => 'Lost SIM'])
        ->assertStatus(303);
    $approval = StaffApproval::query()->where('target_user_id', $this->target->id)->where('status', 'pending')->sole();

    AccessFixtures::signIn($this->approver);
    $this->postJson("/admin/staff-approvals/{$approval->id}/approve", ['phone' => '01922222222'])->assertStatus(303);

    $reset = AccessFixtures::audits('two_factor.reset_by_admin');
    $resetAfter = json_decode((string) DB::table('audit_logs')->where('action', 'two_factor.reset_by_admin')->value('after'), true);
    expect(lockedAdminFresh($this->target)->phone_enc)->toBe(LOCKED_ADMIN_NEW)
        ->and(StaffApproval::query()->findOrFail($approval->id)->status)->toBe('approved')
        ->and(StaffApproval::query()->findOrFail($approval->id)->decided_by)->toBe($this->approver->id)
        ->and($reset)->toHaveCount(1)
        ->and($resetAfter['approved_by_id'] ?? null)->toBe($this->approver->id);
});

it('never lets a locked admin ask for an approval', function (): void {
    $locked = AccessFixtures::staff(['ADM'], 'Locked Admin');
    lockedAdminSetStatus($locked, 'locked');

    expect(fn () => app(RequestStaffApproval::class)->secondStepReset(lockedAdminFresh($locked), $this->target, 'Lost phone'))
        ->toThrow(AuthorizationException::class);

    AccessFixtures::signIn($locked);
    $response = $this->postJson("/admin/staff/{$this->target->id}/reset-second-step", ['reason' => 'Lost phone']);

    expect($response->getStatusCode())->toBe(302)
        ->and((string) $response->headers->get('Location'))->toEndWith('/admin/sign-in')
        ->and(StaffApproval::query()->count())->toBe(0)
        ->and(lockedAdminFresh($this->target)->pin_hash)->not->toBeNull();
});

it('never lets a locked admin approve a request', function (): void {
    $this->postJson("/admin/staff/{$this->target->id}/phone", ['phone' => '01922222222', 'phoneAgain' => '01922222222', 'reason' => 'Lost SIM'])
        ->assertStatus(303);
    $approval = StaffApproval::query()->where('status', 'pending')->sole();
    AccessFixtures::signIn($this->approver);
    lockedAdminSetStatus($this->approver, 'locked');

    expect(fn () => app(DecideStaffApproval::class)->approve(lockedAdminFresh($this->approver), $approval, '01922222222'))
        ->toThrow(AuthorizationException::class);

    $response = $this->postJson("/admin/staff-approvals/{$approval->id}/approve", ['phone' => '01922222222']);

    expect($response->getStatusCode())->toBe(302)
        ->and((string) $response->headers->get('Location'))->toEndWith('/admin/sign-in')
        ->and(StaffApproval::query()->findOrFail($approval->id)->status)->toBe('pending')
        ->and(lockedAdminFresh($this->target)->phone_enc)->toBe(LOCKED_ADMIN_OLD);
});

it('shows the second admin path on the staff page of a locked admin, and the requests its two buttons opened', function (): void {
    lockedAdminSetStatus($this->target, 'locked');
    $url = "/admin/staff/{$this->target->id}";

    $before = lockedAdminProps($this, $url, 'admin/staff/show');
    $phone = $this->postJson("{$url}/phone", ['phone' => '01922222222', 'phoneAgain' => '01922222222', 'reason' => 'Lost SIM']);
    $phone->assertStatus(303);
    lockedAdminAssertToast($phone, 'admin_access.toast.approval_requested');
    $reset = $this->postJson("{$url}/reset-second-step", ['reason' => 'Lost phone']);
    $reset->assertStatus(303);
    lockedAdminAssertToast($reset, 'admin_access.toast.approval_requested');
    $mine = lockedAdminProps($this, $url, 'admin/staff/show');
    AccessFixtures::signIn($this->approver);
    $theirs = lockedAdminProps($this, $url, 'admin/staff/show');
    /** @var list<array<string, mixed>> $mineRows */
    $mineRows = $mine['approvals'];
    /** @var list<array<string, mixed>> $theirsRows */
    $theirsRows = $theirs['approvals'];
    $actions = array_column($mineRows, 'action');
    sort($actions);

    expect($before['needsApprover'])->toBeTrue()
        ->and($before['profile']['status'])->toBe('locked')
        ->and($before['actions']['changePhone'])->toBe(url("{$url}/phone"))
        ->and($before['actions']['resetSecondStep'])->toBe(url("{$url}/reset-second-step"))
        ->and($before['actions']['reopenInvite'])->toBeNull()
        ->and($before['approvals'])->toBe([])
        ->and($mine['needsApprover'])->toBeTrue()
        ->and($actions)->toBe(['second_step_reset', 'staff_phone_change'])
        ->and(array_unique(array_column($mineRows, 'isMine')))->toBe([true])
        ->and(count(array_filter(array_column($theirsRows, 'approveUrl'))))->toBe(2)
        ->and(lockedAdminFresh($this->target)->phone_enc)->toBe(LOCKED_ADMIN_OLD);
});
