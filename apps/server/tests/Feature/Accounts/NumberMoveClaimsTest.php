<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Models\User;
use App\Modules\Accounts\Models\PhoneChangeEvidence;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use Tests\Support\AccessFixtures;
use Tests\Support\AdminPagesContract;
use Tests\Support\ContentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\SettingsFixtures;

/*
 * Review RW8D2, M-4 and L-1 (plan-WP-08 decision 37): what a second request does while one is open. Everybody hears the same
 * answer. The same account and the same number is a second try and brings another photo; another number for the same account
 * is a rival claim, which staff must hear; the same number for another account opens nothing and is written down.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->checker = AccessFixtures::staff(['OPS'], 'Ops Checker');
    $this->approver = AccessFixtures::staff(['OPS'], 'Ops Approver');
    [$this->user] = PeopleFixtures::patient();
    $this->new = FlowsFixtures::phone();
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** One guest submit about $user from $new. @return array<mixed> what the guest sees */
function claimSubmit(User $user, string $new, array $form = []): array
{
    // Codes of one number are far enough apart for the send limit.
    test()->clock->advance('2 minutes');

    return MoveFixtures::seen(MoveFixtures::submit('api', MoveFixtures::ticket($new), MoveFixtures::form($user, $form))->assertStatus(202));
}

function claimMove(): PhoneChangeRequest
{
    return PhoneChangeRequest::query()->where('user_id', test()->user->id)->whereIn('status', ['pending', 'verified'])->sole();
}

/** @return array<string, mixed> the `move` of the page of the open request, held to the contract */
function claimPage(): array
{
    AccessFixtures::signIn(test()->checker);
    $answer = test()->withHeaders(SettingsFixtures::inertia())->get('/admin/phone-moves/'.claimMove()->id)->assertOk();
    test()->flushHeaders();
    $props = array_intersect_key($answer->json('props'), array_flip(['move', 'viewerIsChecker', 'actions']));
    expect(AdminPagesContract::mismatches('admin/accounts/phone-move', $props))->toBe([]);

    return $props['move'];
}

function claimApprove(User $approver): ?string
{
    MoveFixtures::age(claimMove()->id, 72);
    AccessFixtures::signIn($approver);

    return AccessFixtures::problem(fn () => MoveFixtures::approve($approver, claimMove()->id));
}

it('answers a second try, a rival claim, a number busy with another account and a first request byte for byte alike', function (): void {
    [$other] = PeopleFixtures::patient('Karima Khatun');
    [$fresh] = PeopleFixtures::patient('Fresh Person');

    $seen = [
        'first' => claimSubmit($this->user, $this->new),
        'second try' => claimSubmit($this->user, $this->new),
        'rival claim' => claimSubmit($this->user, FlowsFixtures::phone()),
        'busy number' => claimSubmit($other, $this->new),
        'nobody' => claimSubmit($other, $this->new, ['old_phone' => FlowsFixtures::phone()]),
        'another first' => claimSubmit($fresh, FlowsFixtures::phone()),
    ];

    expect(array_unique(array_map(serialize(...), $seen)))->toHaveCount(1, (string) json_encode($seen));
});

it('adds the photo of a second try to the open request, three at the most, and keeps the first match results', function (): void {
    claimSubmit($this->user, $this->new, ['name' => 'Not Her Name']);
    $first = claimMove();

    // The second try guesses the right name: the page still says what the first one gave.
    claimSubmit($this->user, $this->new);

    expect(claimMove()->id)->toBe($first->id)
        ->and(claimPage()['evidence'])->toHaveCount(2)
        ->and(claimPage()['nameMatched'])->toBeFalse()
        ->and(claimPage()['tries'])->toBe(2)
        ->and(AccessFixtures::audits('phone_move.evidence_added'))->toHaveCount(1);

    claimSubmit($this->user, $this->new);
    claimSubmit($this->user, $this->new);

    expect(claimPage()['evidence'])->toHaveCount(3)
        ->and(claimPage()['tries'])->toBe(4)
        ->and(AccessFixtures::audits('phone_move.evidence_added'))->toHaveCount(2)
        ->and(PhoneChangeEvidence::query()->whereNull('request_id')->count())->toBe(1)
        // One warning and one notice, for the one request.
        ->and(AccessFixtures::texts((string) $this->user->phone_enc, 'accounts.phone_move_requested'))->toHaveCount(1)
        ->and(AccessFixtures::notices($this->checker, 'accounts.phone_move_received'))->toBe(1)
        ->and(AccessFixtures::notices($this->checker, 'accounts.phone_move_second_claim'))->toBe(0);
});

it('tells the staff once when another number claims the same account, counts every claim, and an admin must approve', function (): void {
    claimSubmit($this->user, $this->new);
    $first = claimMove();
    expect(claimPage()['otherClaims'])->toBe(0);

    claimSubmit($this->user, FlowsFixtures::phone());
    claimSubmit($this->user, FlowsFixtures::phone());

    $audits = AccessFixtures::audits('phone_move.second_claim');
    expect(claimMove()->id)->toBe($first->id)
        ->and(claimMove()->new_phone_enc)->toBe($this->new)
        ->and($audits)->toHaveCount(2)
        ->and($audits[0]->subject_id)->toBe($first->id)
        ->and(AccessFixtures::notices($this->checker, 'accounts.phone_move_second_claim'))->toBe(1)
        ->and(claimPage()['otherClaims'])->toBe(2)
        ->and(claimPage()['needsAdmin'])->toBeTrue()
        ->and(claimPage()['evidence'])->toHaveCount(1);
    $this->flushHeaders();
    $rows = $this->withHeaders(SettingsFixtures::inertia())->get('/admin/phone-moves')->assertOk()->json('props.moves.data');
    $this->flushHeaders();
    expect($rows[0]['otherClaims'])->toBe(2);

    MoveFixtures::check($this->checker, $first->id);
    expect(claimApprove($this->approver))->toBe('phone_move_needs_admin')
        ->and(claimApprove(AccessFixtures::staff(['ADM'], 'Admin One')))->toBeNull();
});

it('opens nothing for a number that waits for another account, and writes it on the open request', function (): void {
    [$other] = PeopleFixtures::patient('Karima Khatun');
    claimSubmit($this->user, $this->new);

    claimSubmit($other, $this->new);

    $audits = AccessFixtures::audits('phone_move.other_account');
    expect(PhoneChangeRequest::query()->where('user_id', $other->id)->count())->toBe(0)
        ->and($audits)->toHaveCount(1)
        ->and($audits[0]->subject_id)->toBe(claimMove()->id)
        ->and(claimPage()['otherAccounts'])->toBe(1)
        ->and(claimPage()['otherClaims'])->toBe(0)
        ->and(claimPage()['needsAdmin'])->toBeFalse()
        ->and(claimPage()['evidence'])->toHaveCount(1)
        // The other owner hears nothing: nothing was asked for that can still happen.
        ->and(AccessFixtures::texts((string) $other->phone_enc))->toBe([]);

    // Once the request is closed the number is free again.
    claimMove()->forceFill(['status' => 'rejected', 'new_phone_enc' => null])->save();
    claimSubmit($other, $this->new);
    expect(PhoneChangeRequest::query()->where('user_id', $other->id)->where('status', 'pending')->count())->toBe(1);
});

it('names nobody and no number in the notice of a second claim', function (): void {
    claimSubmit($this->user, $this->new);
    claimSubmit($this->user, $rival = FlowsFixtures::phone());

    $notice = Notification::query()->where('template_key', 'accounts.phone_move_second_claim')->where('user_id', $this->checker->id)->sole();
    $words = $notice->title.' '.$notice->body_enc;
    expect($words)->not->toContain('Rahima')
        ->and($words)->not->toContain(substr($rival, -4))
        ->and($notice->data)->toMatchArray(['type' => 'phone_move', 'id' => claimMove()->id]);
});
