<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\Family\TransferHolder;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Support\SwitchedOff;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\TicketKind;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decision 51 (CR-28), part F1: what still works around a switched-off person and what does not. The record
 * itself, the lists, the sign-in and the texts have their own files (PersonAccessMatrixTest, SwitchedOffListsTest,
 * SwitchedOffFamilyActionsTest, Foundation/SwitchedOffSignInTest, Core/Notify/DeliverToSwitchedOffTest); here are the
 * invitations, the number, the locks, and the way back after a wrong number move.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient('Salma Khatun');
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

function soOff(?Person $person = null, ?User $by = null, array $row = []): DataRightsRequest
{
    $request = DeletionFixtures::off($person ?? test()->person, $by ?? test()->user, $row);
    test()->user->refresh();

    return $request;
}

function soChecked(): void
{
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
}

/* Invitations. */

it('lets nobody in on the word of an inviter who is switched off, and again once they are back', function (string $kind): void {
    [$guest] = PeopleFixtures::patient('Nasrin');
    $group = PeopleFixtures::group($this->person);
    PeopleFixtures::web($this->user, stepUp: true);
    if ($kind === 'an adult of the family') {
        PeopleFixtures::form('post', "/app/family/{$group->id}/invitations", ['phone' => (string) $guest->phone_enc, 'confirmed' => true, 'relationship' => 'spouse'])->assertSessionHasNoErrors();
        $code = (string) PeopleFixtures::page('/app/family/invite')[1]['issuedCode'];
        $answer = ['code' => $code, 'ticks' => ['family_membership' => true], 'versions' => ['family_membership' => 1]];
    } else {
        PeopleFixtures::form('post', "/app/people/{$this->person->id}/caregivers",
            ['phone' => (string) $guest->phone_enc, 'confirmed' => true, 'scopes' => ['bookings'], 'end_preset_days' => 30, 'versions' => ['caregiver_link' => 1]])->assertSessionHasNoErrors();
        $answer = ['code' => (string) PeopleFixtures::page("/app/people/{$this->person->id}/caregivers/new")[1]['issuedCode']];
    }
    $row = AccountInvitation::query()->sole();
    $request = soOff();
    PeopleFixtures::web($guest);

    $refused = PeopleFixtures::form('post', "/app/invitations/{$row->id}/accept", $answer, '/app/invitations');

    expect(PeopleFixtures::errors($refused))->toBe(['form' => __('accounts_errors.invitation_ended')])
        ->and(CaregiverLink::query()->count() + FamilyMember::query()->where('member_role', 'adult')->count())->toBe(0)
        ->and($row->refresh()->status)->toBe('pending');

    // Nothing of the invitation was touched by the accept or by the refusal: after the return it still works.
    $request->forceFill(['status' => 'cancelled'])->save();
    $this->user->forceFill(['status' => 'active', 'closed_at' => null])->save();
    soChecked();
    PeopleFixtures::form('post', "/app/invitations/{$row->id}/accept", $answer, '/app/invitations')->assertSessionHasNoErrors();
    expect($row->refresh()->status)->toBe('accepted');
})->with(['an adult of the family', 'a caregiver']);

it('brings no removed dependant back into the family while a deletion of them waits', function (): void {
    // A long restore window: by the days alone the family could still bring the child back.
    MoveFixtures::setting('accounts.dependant_restore_days', 90);
    [$holder, , $group, $child] = RightsFixtures::family();
    RightsFixtures::remove($holder, $group, $child);
    $this->clock->advance('31 days');
    $request = soOff($child, AccessFixtures::staff(['OPS'], 'Ops One'), ['origin' => 'operations']);
    PeopleFixtures::web($holder);

    PeopleFixtures::form('post', "/app/family/{$group->id}/dependants/{$child->id}/restore")->assertNotFound();

    expect($child->refresh()->deleted_at)->not->toBeNull()->and($request->refresh()->status)->toBe('switched_off');
});

/* The number. */

it('offers no second account on the number: a new sign-up meets the account that waits', function (): void {
    soOff();
    $phone = (string) $this->user->phone_enc;
    FlowsFixtures::apiSignIn($this->user, pin: null)->assertJsonPath('next_step', 'second_step');
    // A sign-up ticket won before, on a page that stayed open.
    $ticket = app(IssueTicket::class)->handle(TicketKind::SignUp, Surface::PatientApp, (string) $this->user->phone_hash, 'patient', null, state: ['phone' => $phone])->ticket;
    $before = User::query()->count();

    $this->postJson('/api/v1/auth/register', AccountsFlowsFixtures::registerBody($ticket))->assertStatus(409);

    expect(User::query()->count())->toBe($before)->and($this->user->refresh()->status)->toBe('closed');
});

it('moves a lost number of a switched-off account through support, and changes nothing else about it', function (): void {
    $request = soOff();
    $before = [$this->user->closed_at?->getTimestamp(), $request->getRawOriginal()];
    $new = FlowsFixtures::phone();
    $checker = AccessFixtures::staff(['OPS'], 'Ops Checker');
    $admin = AccessFixtures::staff(['ADM'], 'Admin One');

    $move = MoveFixtures::request($this->user, $new);
    expect(AccessFixtures::texts((string) $this->user->phone_enc, 'accounts.phone_move_requested'))->toHaveCount(1);
    MoveFixtures::check($checker, $move->id);
    AccessFixtures::signIn($admin);
    MoveFixtures::approve($admin, $move->id);
    soChecked();

    $this->user->refresh();
    expect($move->refresh()->status)->toBe('completed')
        ->and($this->user->phone_enc)->toBe($new)
        ->and($this->user->status)->toBe('closed')
        ->and($this->user->pin_reset_required)->toBeTrue()
        ->and([$this->user->closed_at?->getTimestamp(), $request->refresh()->getRawOriginal()])->toBe($before);
});

/* The locks. */

it('locks a switched-off account by the owner\'s link, and an unlock by staff gives the wait back', function (): void {
    $request = soOff();
    $closedAt = $this->user->closed_at?->getTimestamp();
    MoveFixtures::moved($this->user, FlowsFixtures::phone());
    $old = (string) PhoneChangeRequest::query()->sole()->getAttribute('old_phone_hash');

    MoveFixtures::freeze($this->user, $old);
    expect($this->user->status)->toBe('locked')->and($this->user->closed_at?->getTimestamp())->toBe($closedAt);

    AccessFixtures::signIn(AccessFixtures::staff(['ADM'], 'Admin One'));
    PeopleFixtures::form('post', "/admin/accounts/{$this->user->id}/unlock", ['reason' => 'The owner proved who they are'], '/admin/accounts')->assertSessionHasNoErrors();
    soChecked();

    expect($this->user->refresh()->status)->toBe('closed')
        ->and($this->user->closed_at?->getTimestamp())->toBe($closedAt)
        ->and($request->refresh()->status)->toBe('switched_off');
});

/* The way back after a wrong number move (decision 37): whoever had the account since did not speak for its owner. */

/** Salma's account is moved away and her old number asks for it back; checked, ready for an approval. */
function soWayBack(User $user, string $old): PhoneChangeRequest
{
    // The link of the old number locks the account, also a switched-off one.
    MoveFixtures::freeze($user, (string) PhoneChangeRequest::query()->where('user_id', $user->id)->where('status', 'completed')->sole()->getAttribute('old_phone_hash'));
    MoveFixtures::wayBack($user, $old);
    $request = PhoneChangeRequest::query()->where('user_id', $user->id)->where('returns', true)->sole();
    MoveFixtures::age($request->id, 72);
    MoveFixtures::check(AccessFixtures::staff(['OPS'], 'Ops Checker'), $request->id);

    return $request->refresh();
}

function soApprove(PhoneChangeRequest $request): void
{
    $admin = AccessFixtures::staff(['ADM'], 'Admin One');
    AccessFixtures::signIn($admin);
    MoveFixtures::approve($admin, $request->id);
}

it('takes back every deletion asked since the wrong move, and an account switched off by one is on again', function (string $status): void {
    $group = PeopleFixtures::group($this->person);
    $child = PeopleFixtures::dependant($group);
    // Without another adult the database refuses to switch the holder off (003090, the last-adult rule).
    PeopleFixtures::adult($group, PeopleFixtures::patient('Nasrin')[1]);
    $old = (string) $this->user->phone_enc;
    MoveFixtures::moved($this->user, FlowsFixtures::phone(), ago: '3 days');
    $at = CarbonImmutable::now()->subDays(2);
    $own = $status === 'switched_off' ? soOff(row: ['created_at' => $at]) : DeletionFixtures::asked($this->person, $this->user, ['created_at' => $at, 'status' => $status]);
    $forChild = $status === 'switched_off' ? soOff($child, $this->user, ['created_at' => $at]) : DeletionFixtures::asked($child, $this->user, ['created_at' => $at, 'status' => $status]);
    $correction = DataRightsRequest::factory()->create(['person_id' => $this->person->id, 'requested_by' => $this->user->id, 'type' => 'correction', 'status' => 'received', 'details_enc' => 'Wrong name', 'created_at' => $at]);

    $request = soWayBack($this->user->refresh(), $old);
    expect($this->user->status)->toBe('locked');
    soApprove($request);
    soChecked();

    $this->user->refresh();
    expect($this->user->status)->toBe('active')
        ->and($this->user->closed_at)->toBeNull()
        ->and($this->user->phone_enc)->toBe($old)
        ->and($this->user->frozen_phone_hash)->toBeNull()
        ->and([$own->refresh()->status, $forChild->refresh()->status])->toBe(['cancelled', 'cancelled'])
        ->and($correction->refresh()->status)->toBe('received')
        ->and(app(SwitchedOff::class)->isOff($this->person->id))->toBeFalse()
        ->and(app(SwitchedOff::class)->isOff($child->id))->toBeFalse();
    $audits = AccessFixtures::audits('data_request.cancelled');
    expect($audits)->toHaveCount(2)->and(array_unique(array_column($audits, 'reason')))->toBe(['number_returned']);
    if ($status === 'switched_off') {
        // The owner reads it on the number that is theirs again.
        expect(AccessFixtures::texts($old, 'accounts.deletion_kept'))->toHaveCount(1);
    }
})->with(['switched_off', 'received', 'in_progress']);

it('leaves a deletion the owner asked for before the wrong move: the account waits on, with its days as they were', function (): void {
    $own = soOff(row: ['created_at' => CarbonImmutable::now()->subDays(10), 'switched_off_at' => CarbonImmutable::now()->subDays(5)]);
    $closedAt = $this->user->closed_at?->getTimestamp();
    $before = $own->getRawOriginal();
    $old = (string) $this->user->phone_enc;
    MoveFixtures::moved($this->user, FlowsFixtures::phone(), ago: '3 days');

    soApprove(soWayBack($this->user->refresh(), $old));
    soChecked();

    $this->user->refresh();
    expect($this->user->status)->toBe('closed')
        ->and($this->user->closed_at?->getTimestamp())->toBe($closedAt)
        ->and($this->user->phone_enc)->toBe($old)
        ->and($this->user->frozen_phone_hash)->toBeNull()
        ->and($own->refresh()->getRawOriginal())->toBe($before)
        ->and(AccessFixtures::audits('data_request.cancelled'))->toBe([]);
    // A new PIN first, as after every move, and then the gate where the owner decides.
    FlowsFixtures::apiSignIn($this->user, pin: null)->assertJsonPath('gate', 'pin_reset_required');
});

it('gives a family to no adult who is switched off, when the number comes back', function (bool $another): void {
    [$holder, $person] = PeopleFixtures::patient('Rahima Begum');
    $old = (string) $holder->phone_enc;
    $first = PeopleFixtures::group($person);
    DB::table('family_members')->where('family_group_id', $first->id)->update(['joined_at' => CarbonImmutable::now()->subDays(9)]);
    MoveFixtures::moved($holder, FlowsFixtures::phone(), ago: '1 day');
    // Since the move the account let somebody in, gave them the family and began a second one, where Salma was longest.
    [$guest, $guestPerson] = PeopleFixtures::patient('New Adult');
    $since = CarbonImmutable::now()->subHours(3);
    AccountInvitation::factory()->create([
        'family_group_id' => $first->id, 'invited_by' => $holder->id, 'phone_hash' => $guest->phone_hash, 'status' => 'accepted', 'accepted_user_id' => $guest->id,
        'responded_at' => $since, 'created_at' => $since, 'expires_at' => $since->addDays(7),
    ]);
    $row = PeopleFixtures::adult($first, $guestPerson);
    DB::table('family_members')->where('id', $row->id)->update(['joined_at' => $since]);
    AccessFixtures::signIn($holder);
    app(TransferHolder::class)->handle($holder, $first->id, $row->id);
    $second = PeopleFixtures::group($person);
    $longest = PeopleFixtures::adult($second, $this->person);
    DB::table('family_members')->where('id', $longest->id)->update(['joined_at' => CarbonImmutable::now()->subHours(2)]);
    if ($another) {
        [$karima, $karimaPerson] = PeopleFixtures::patient('Karima');
        PeopleFixtures::adult($second, $karimaPerson);
    }
    soOff();
    $request = soWayBack($holder->refresh(), $old);

    if ($another) {
        soApprove($request);
        soChecked();
        expect($second->refresh()->holder_user_id)->toBe($karima->id)->and($holder->refresh()->status)->toBe('active');
    } else {
        // Nobody who can sign in: staff must settle it first, and nothing has moved.
        expect(AccessFixtures::problem(fn () => soApprove($request)))->toBe('phone_move_family_without_holder')
            ->and($second->refresh()->holder_user_id)->toBe($holder->id)
            ->and($holder->refresh()->status)->toBe('locked');
    }
    expect(FamilyMember::query()->where('person_id', $this->person->id)->sole()->member_role)->toBe('adult');
})->with(['an adult in use stays too' => true, 'nobody else stays' => false]);
