<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Modules\Foundation\Models\StaffApproval;
use App\Modules\Foundation\Support\StaffTexts;
use Tests\Support\AccessFixtures;

/*
 * WP-09 security review 19 Dec, finding on FIX-1 (MEDIUM): the approver sees only the masked new number, so a rogue
 * requester could put in their own number and the approver could not tell. Now:
 * - approving a phone change needs the full new number typed by the approver (confirmed with the staff member out of
 *   band); the server compares its blind index with the request's payload hash under the lock and refuses a mismatch
 *   with 422 on `phone`: nothing spent, the attempt audited. The pages keep showing only the masked number;
 * - when the change runs, a text goes to the OLD number and an in-app notice to the account itself;
 * - when the request is written, the account itself is told in-app that a change of its number was asked.
 */

const PHONE_CHECK_OLD = '+8801711111111';

const PHONE_CHECK_NEW = '+8801922222222';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->requester = AccessFixtures::staff(['ADM'], 'First Admin');
    $this->approver = AccessFixtures::staff(['ADM'], 'Second Admin');
    $this->target = AccessFixtures::staff(['ADM'], 'Target Admin');
    $this->target->forceFill(['phone_enc' => PHONE_CHECK_OLD, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, PHONE_CHECK_OLD)])->save();
    AccessFixtures::signIn($this->requester);
    $this->postJson("/admin/staff/{$this->target->id}/phone", ['phone' => '01922222222', 'phoneAgain' => '01922222222', 'reason' => 'Lost SIM'])
        ->assertStatus(303);
    $this->approval = StaffApproval::query()->where('status', 'pending')->sole();
    $this->url = "/admin/staff-approvals/{$this->approval->id}/approve";
    AccessFixtures::signIn($this->approver);
});

function phoneCheckNumber(User $user): ?string
{
    return User::query()->findOrFail($user->id)->phone_enc;
}

it('tells the account itself in-app that a change of its number was asked', function (): void {
    expect(AccessFixtures::notices($this->target, 'security.staff_phone_change_requested'))->toBe(1)
        ->and(AccessFixtures::notices($this->approver, 'security.staff_phone_change_requested'))->toBe(0);
});

it('refuses an approval without the full new number: 422 on phone, nothing spent', function (): void {
    $this->postJson($this->url)->assertUnprocessable()->assertJsonValidationErrors('phone');
    $this->postJson($this->url, ['phone' => '0123'])->assertUnprocessable()->assertJsonValidationErrors('phone');

    expect(StaffApproval::query()->findOrFail($this->approval->id)->status)->toBe('pending')
        ->and(phoneCheckNumber($this->target))->toBe(PHONE_CHECK_OLD);
});

it('refuses another number than the one asked for, audits the attempt and spends nothing', function (): void {
    $this->postJson($this->url, ['phone' => '01933333333'])->assertUnprocessable()
        ->assertJsonPath('code', 'approval_phone_mismatch')->assertJsonValidationErrors('phone');

    $audits = AccessFixtures::audits('staff_approval.phone_mismatch');
    expect(StaffApproval::query()->findOrFail($this->approval->id)->status)->toBe('pending')
        ->and(phoneCheckNumber($this->target))->toBe(PHONE_CHECK_OLD)
        ->and($audits)->toHaveCount(1)
        ->and($audits[0]->actor_user_id)->toBe($this->approver->id)
        ->and($audits[0]->subject_id)->toBe($this->approval->id)
        ->and((string) $audits[0]->after)->not->toContain('1933333333');
});

it('answers an Inertia approval with the words on the phone field', function (): void {
    $this->withHeaders(['X-Inertia' => 'true'])->post($this->url, ['phone' => '01933333333'])
        ->assertStatus(303)->assertSessionHasErrors('phone');

    expect(StaffApproval::query()->findOrFail($this->approval->id)->status)->toBe('pending');
});

it('makes the change with the right number: a text to the old number and a notice to the account itself', function (): void {
    $this->postJson($this->url, ['phone' => '01922-222222'])->assertStatus(303);

    expect(phoneCheckNumber($this->target))->toBe(PHONE_CHECK_NEW)
        ->and(StaffApproval::query()->findOrFail($this->approval->id)->status)->toBe('approved')
        ->and(AccessFixtures::texts(PHONE_CHECK_OLD, StaffTexts::PHONE_CHANGED_OLD))->toHaveCount(1)
        ->and(AccessFixtures::notices($this->target, 'security.staff_own_phone_changed'))->toBe(1);
});

it('keeps the full number off the list page', function (): void {
    $response = $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])
        ->get('/admin/staff-approvals');

    expect((string) $response->getContent())->not->toContain('1922222222')->toContain('*******222');
});
