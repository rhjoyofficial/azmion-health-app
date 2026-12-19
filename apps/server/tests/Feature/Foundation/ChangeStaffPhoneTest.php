<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Models\User;
use App\Modules\Foundation\Actions\ChangeStaffPhone;
use App\Modules\Foundation\Models\AuthTicket;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\Models\StaffApproval;
use App\Modules\Foundation\Support\SecondAdminApproval;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\AccessFixtures;

/*
 * A staff member's phone number after a lost SIM (plan-WP-09 decision 54, POST /admin/staff/{user}/phone): ADM, a fresh
 * step-up, a reason; staff and partner kinds only; never one's own account (403 cannot_change_own_phone). The new number
 * through BdPhone, refused when it holds an account of that kind (409 phone_in_use). One transaction under the target's
 * row lock: the new phone; every device signed out; every open ticket of the account spent (as a staff lock does, PR
 * #17); the second step cleared with a new 24 hour enrolment window through ResetSecondStep's own path, so a second ADM
 * approves when the target holds ADM, and the last enrolled admin is never left out (409 last_admin). Audit
 * `staff.phone_changed` with both numbers masked to their last three digits; after commit a notice to every admin and a
 * text to the OLD and to the NEW number.
 */

const CHANGE_PHONE_OLD = '+8801711111111';

const CHANGE_PHONE_NEW = '+8801922222222';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = AccessFixtures::actor(['ADM']);
    $this->target = AccessFixtures::staff(['OPS'], 'Lost Sim');
    $this->target->forceFill(['phone_enc' => CHANGE_PHONE_OLD, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, CHANGE_PHONE_OLD)])->save();
});

function changeStaffPhone(User $actor, User $target, string $phone = '01922-222222', ?User $approver = null, string $reason = 'Lost SIM card'): void
{
    app(ChangeStaffPhone::class)->handle($actor, $target, $phone, $reason, $approver === null ? null : changeStaffPhoneConsent($actor, $target, $approver));
}

/** A pending request of $actor for the number CHANGE_PHONE_NEW of $target, and $approver's consent to it (FIX-1). */
function changeStaffPhoneConsent(User $actor, User $target, User $approver): SecondAdminApproval
{
    $approval = StaffApproval::query()->where('target_user_id', $target->id)->where('status', 'pending')->first() ?? new StaffApproval;
    $approval->exists || $approval->forceFill(['action' => StaffApproval::PHONE_CHANGE, 'target_user_id' => $target->id, 'requested_by' => $actor->id,
        'payload_hash' => BlindIndex::of(BlindIndex::PHONE, CHANGE_PHONE_NEW), 'new_phone_enc' => CHANGE_PHONE_NEW, 'reason' => 'Lost SIM card',
        'status' => 'pending', 'expires_at' => CarbonImmutable::now()->addHour(), 'created_at' => CarbonImmutable::now(), 'updated_at' => CarbonImmutable::now()])->save();

    return new SecondAdminApproval($approval->id, $approver, StaffApproval::PHONE_CHANGE);
}

it('writes the new number, signs out every device, spends every open ticket and opens a new enrolment window', function (): void {
    $device = DeviceSession::factory()->create(['user_id' => $this->target->id, 'app' => 'web', 'platform' => 'web']);
    $ticket = AuthTicket::factory()->create(['user_id' => $this->target->id, 'kind' => 'pin_reset', 'account_kind' => 'staff', 'surface' => 'admin']);

    changeStaffPhone($this->admin, $this->target);

    $user = User::query()->findOrFail($this->target->id);
    $twoFactor = DB::table('user_two_factor')->where('user_id', $user->id)->first();
    expect($user->phone_enc)->toBe(CHANGE_PHONE_NEW)
        ->and($user->phone_hash)->toBe(BlindIndex::of(BlindIndex::PHONE, CHANGE_PHONE_NEW))
        ->and($user->pin_hash)->toBeNull()
        ->and(DeviceSession::query()->findOrFail($device->id)->revoked_at)->not->toBeNull()
        ->and(AuthTicket::query()->findOrFail($ticket->id)->consumed_at)->not->toBeNull()
        ->and($twoFactor->method)->toBe('pin')
        ->and($twoFactor->enabled)->toBeTrue()
        ->and(CarbonImmutable::parse($twoFactor->enrol_until)->equalTo(CarbonImmutable::now()->addHours(24)))->toBeTrue()
        ->and($twoFactor->enrol_opened_by)->toBe($this->admin->id);
});

it('writes the audit row with both numbers masked to their last three digits', function (): void {
    changeStaffPhone($this->admin, $this->target);

    $audit = AccessFixtures::audits('staff.phone_changed');
    $after = json_decode((string) $audit[0]->after, true);
    expect($audit)->toHaveCount(1)
        ->and($audit[0]->subject_id)->toBe($this->target->id)
        ->and($audit[0]->reason)->toBe('Lost SIM card')
        ->and($after['old_phone_masked'])->toBe('*******111')
        ->and($after['new_phone_masked'])->toBe('*******222')
        ->and((string) $audit[0]->after)->not->toContain('1711111111')
        ->and((string) $audit[0]->after)->not->toContain('1922222222');
});

it('texts the old number and the new one after the save, and tells every admin', function (): void {
    changeStaffPhone($this->admin, $this->target);

    expect(AccessFixtures::texts(CHANGE_PHONE_OLD))->toHaveCount(1)
        ->and(AccessFixtures::texts(CHANGE_PHONE_OLD)[0])->toContain('Dorodi')
        ->and(AccessFixtures::texts(CHANGE_PHONE_NEW))->toHaveCount(1)
        ->and(AccessFixtures::texts(CHANGE_PHONE_NEW)[0])->toContain(url('/admin/sign-in'))
        ->and(AccessFixtures::notices($this->admin, 'security.staff_phone_changed'))->toBe(1);
});

it('never changes the own number of the admin (403 cannot_change_own_phone)', function (): void {
    expect(AccessFixtures::problem(fn () => changeStaffPhone($this->admin, $this->admin)))->toBe('cannot_change_own_phone');
});

it('refuses a number that holds a staff account already (409), not one of a patient, and a wrong number', function (): void {
    $holder = AccessFixtures::staff(['FIN'], 'Holder');
    $holder->forceFill(['phone_enc' => CHANGE_PHONE_NEW, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, CHANGE_PHONE_NEW)])->save();
    User::factory()->kind('patient')->withPhone('+8801833333333')->create();

    expect(AccessFixtures::problem(fn () => changeStaffPhone($this->admin, $this->target)))->toBe('phone_in_use')
        ->and(AccessFixtures::problem(fn () => changeStaffPhone($this->admin, $this->target, '0123')))->toBe('phone_invalid')
        ->and(User::query()->findOrFail($this->target->id)->phone_enc)->toBe(CHANGE_PHONE_OLD)
        ->and(AccessFixtures::problem(fn () => changeStaffPhone($this->admin, $this->target, '01833333333')))->toBeNull()
        ->and(User::query()->findOrFail($this->target->id)->phone_enc)->toBe('+8801833333333');
});

it('changes the number of an admin only with a second admin approving', function (): void {
    $targetAdmin = AccessFixtures::staff(['ADM'], 'Target Admin');
    $approver = AccessFixtures::staff(['ADM'], 'Approver Admin');

    expect(AccessFixtures::problem(fn () => changeStaffPhone($this->admin, $targetAdmin)))->toBe('approver_required')
        ->and(AccessFixtures::problem(fn () => changeStaffPhone($this->admin, $targetAdmin, approver: $this->admin)))->toBe('approver_required')
        ->and(AccessFixtures::problem(fn () => changeStaffPhone($this->admin, $targetAdmin, approver: $this->target)))->toBe('approver_required')
        ->and(AccessFixtures::problem(fn () => changeStaffPhone($this->admin, $targetAdmin, approver: $approver)))->toBeNull()
        ->and(User::query()->findOrFail($targetAdmin->id)->phone_enc)->toBe(CHANGE_PHONE_NEW);
});

it('never leaves the company without an enrolled admin (409 last_admin)', function (): void {
    $targetAdmin = AccessFixtures::staff(['ADM'], 'Target Admin');
    $approver = AccessFixtures::staff(['ADM'], 'Approver Admin');
    // Neither the actor nor the approver can sign in today: the target is the last enrolled admin.
    AccessFixtures::notEnrolled($this->admin, $targetAdmin);
    AccessFixtures::notEnrolled($approver, $targetAdmin);

    expect(AccessFixtures::problem(fn () => changeStaffPhone($this->admin, $targetAdmin, approver: $approver)))->toBe('last_admin')
        ->and(User::query()->findOrFail($targetAdmin->id)->pin_hash)->not->toBeNull();
});

it('asks for a fresh step-up and a reason', function (): void {
    expect(fn () => changeStaffPhone($this->admin, $this->target, reason: ''))->toThrow(ValidationException::class);

    AccessFixtures::signIn($this->admin, stepUp: false);
    expect(AccessFixtures::problem(fn () => changeStaffPhone($this->admin, $this->target)))->toBe('step_up_required')
        ->and(User::query()->findOrFail($this->target->id)->phone_enc)->toBe(CHANGE_PHONE_OLD);
});

it('changes the number through POST /admin/staff/{user}/phone, typed twice', function (): void {
    $url = "/admin/staff/{$this->target->id}/phone";

    $this->postJson($url, ['phone' => '01922222222', 'phoneAgain' => '01922222223', 'reason' => 'Lost SIM'])
        ->assertStatus(422)->assertJsonValidationErrors('phoneAgain');
    $this->postJson($url, ['phone' => '01922222222', 'phoneAgain' => '01922-222222', 'reason' => 'Lost SIM'])->assertStatus(303);
    $this->postJson("/admin/staff/{$this->admin->id}/phone", ['phone' => '01933333333', 'phoneAgain' => '01933333333', 'reason' => 'Self'])
        ->assertForbidden()->assertJsonPath('code', 'cannot_change_own_phone');

    expect(User::query()->findOrFail($this->target->id)->phone_enc)->toBe(CHANGE_PHONE_NEW);
});
