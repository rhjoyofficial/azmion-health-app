<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\Support\SignOutPatientDevices;
use App\Modules\Accounts\Models\AccountInvitation;
use Tests\Support\AccessFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;

/*
 * Whoever held the phone may have sent invitations with it (reviews RW8AF F1 and RW8AF2 finding 1): a number move by support
 * and "sign out everywhere" end the invitations the account has sent, as they end its tickets, each with its reason.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->checker = AccessFixtures::staff(['OPS'], 'Ops Checker');
    $this->approver = AccessFixtures::staff(['OPS'], 'Ops Approver');
    [$this->user] = PeopleFixtures::patient();
    $this->sent = AccountInvitation::factory()->create(['invited_by' => $this->user->id]);
    $this->answered = AccountInvitation::factory()->create(['invited_by' => $this->user->id, 'status' => 'declined', 'responded_at' => $this->clock->now()]);
    // To the same number, from somebody else: it is the sender's.
    $this->received = AccountInvitation::factory()->create(['phone_hash' => $this->user->phone_hash]);
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

function supportEndedInvitations(string $reason): void
{
    $rows = AccessFixtures::audits('invitation.cancelled');
    expect([test()->sent->refresh()->status, test()->answered->refresh()->status, test()->received->refresh()->status])->toBe(['cancelled', 'declined', 'pending'])
        ->and(array_column($rows, 'subject_id'))->toBe([test()->sent->id])
        ->and($rows[0]->reason)->toBe($reason);
}

it('ends the invitations the account has sent when support moves its number, and not before', function (): void {
    $move = MoveFixtures::request($this->user);
    MoveFixtures::check($this->checker, $move->id);
    expect($this->sent->refresh()->status)->toBe('pending');
    AccessFixtures::signIn($this->approver);

    MoveFixtures::approve($this->approver, $move->id);

    supportEndedInvitations('phone_moved');
});

it('ends the invitations the account has sent with "sign out everywhere"', function (): void {
    app(SignOutPatientDevices::class)->handle($this->checker, $this->user->id, 'The phone was stolen today');

    supportEndedInvitations('signed_out_everywhere');
    expect(User::query()->findOrFail($this->user->id)->status)->toBe('active');
});
