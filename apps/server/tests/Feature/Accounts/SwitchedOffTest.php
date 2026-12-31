<?php

declare(strict_types=1);

use App\Core\Ids\SystemActor;
use App\Models\User;
use App\Modules\Accounts\Actions\Family\LeaveFamily;
use App\Modules\Accounts\Actions\Family\TransferHolder;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyGroup;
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
            ['phone' => (string) $guest->phone_enc, 'confirmed' => true, 'scopes' => ['bookings'], 'end_preset_days' => 30, 'versions' => ['caregiver_link' => 2]])->assertSessionHasNoErrors();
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

    PeopleFixtures::form('post', "/app/family/{$group->id}/dependants/{$child->id}/restore")->assertStatus(303)->assertSessionHasErrors('form');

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

/** The same on the staff page, which says what happened. */
function soApproveOnPage(PhoneChangeRequest $request): string
{
    RightsFixtures::panel(AccessFixtures::staff(['ADM'], 'Admin One'), stepUp: true);
    test()->post('/admin/phone-moves/'.$request->id.'/approve', MoveFixtures::approval($request->refresh()))->assertStatus(303);

    return (string) session('inertia.flash_data.toast.message');
}

/** An adult who came in $ago ago by an invitation of $by. @return array{0: User, 1: Person, 2: FamilyMember} */
function soLetIn(FamilyGroup $group, User $by, string $name, string $ago): array
{
    [$user, $person] = PeopleFixtures::patient($name);
    $at = CarbonImmutable::now()->sub($ago);
    AccountInvitation::factory()->create([
        'family_group_id' => $group->id, 'invited_by' => $by->id, 'phone_hash' => $user->phone_hash, 'status' => 'accepted', 'accepted_user_id' => $user->id,
        'responded_at' => $at, 'created_at' => $at, 'expires_at' => $at->addDays(7),
    ]);
    $row = PeopleFixtures::adult($group, $person);
    DB::table('family_members')->where('id', $row->id)->update(['joined_at' => $at]);

    return [$user->refresh(), $person, $row->refresh()];
}

/**
 * Salma holds a family since long ago, her number was moved away three days ago, and since then a stranger was let in.
 *
 * @return array{group: FamilyGroup, old: string, stranger: User, strangerPerson: Person, strangerRow: FamilyMember}
 */
function soTakenOver(): array
{
    $group = PeopleFixtures::group(test()->person);
    DB::table('family_members')->where('family_group_id', $group->id)->update(['joined_at' => CarbonImmutable::now()->subDays(20)]);
    $old = (string) test()->user->phone_enc;
    MoveFixtures::moved(test()->user, FlowsFixtures::phone(), ago: '3 days');
    [$stranger, $strangerPerson, $strangerRow] = soLetIn($group, test()->user, 'A Stranger', '2 days');

    return ['group' => $group, 'old' => $old, 'stranger' => $stranger, 'strangerPerson' => $strangerPerson, 'strangerRow' => $strangerRow];
}

/** Whoever has the account gives the family to this adult. */
function soGiveTo(FamilyGroup $group, FamilyMember $row): void
{
    AccessFixtures::signIn(test()->user);
    app(TransferHolder::class)->handle(test()->user, $group->id, $row->id);
}

/** The deletion the owner had asked for ten days ago, accepted yesterday. */
function soOlder(): DataRightsRequest
{
    return soOff(row: ['created_at' => CarbonImmutable::now()->subDays(10), 'switched_off_at' => CarbonImmutable::now()->subDay()]);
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

// plan-WP-25 decision 14: this person was erased already, and only a copy brought them back. A number that returns opens nothing.
it('leaves the wait of somebody who came back with a copy as it is, whenever the number was moved', function (): void {
    $old = (string) $this->user->phone_enc;
    MoveFixtures::moved($this->user, FlowsFixtures::phone(), ago: '3 days');
    $own = soOff(row: ['origin' => 'restore', 'requested_by' => SystemActor::ID, 'created_at' => CarbonImmutable::now()->subDays(2)]);

    soApprove(soWayBack($this->user->refresh(), $old));
    soChecked();

    expect($this->user->refresh()->status)->toBe('closed')->and($own->refresh()->status)->toBe('switched_off')
        ->and(AccessFixtures::audits('data_request.cancelled'))->toBe([])->and(AccessFixtures::audits('deletion.accept_undone'))->toBe([]);
});

// Review RW8F1, M1: this approval ended in the refusal of the database, every time.
it('takes the accept of the owner\'s own older deletion back when nobody else is left for the dependants', function (bool $given): void {
    ['group' => $group, 'old' => $old, 'strangerRow' => $row] = soTakenOver();
    $child = PeopleFixtures::dependant($group);
    if ($given) {
        soGiveTo($group, $row);
    }
    $own = soOlder();
    $request = soWayBack($this->user->refresh(), $old);

    $said = soApproveOnPage($request);
    soChecked();

    $this->user->refresh();
    $own->refresh();
    expect($this->user->status)->toBe('active')
        ->and($this->user->closed_at)->toBeNull()
        ->and($this->user->phone_enc)->toBe($old)
        ->and($own->status)->toBe('in_progress')
        ->and([$own->accepted_by, $own->switched_off_at, $own->erase_after])->toBe([null, null, null])
        ->and($row->refresh()->left_at)->not->toBeNull()
        ->and($group->refresh()->holder_user_id)->toBe($this->user->id)
        ->and($child->refresh()->deleted_at)->toBeNull()
        ->and($said)->toBe(__('accounts.phone_move.toast.returned_undone', [], 'en'))
        ->and($said)->toContain('in progress');
    $audits = AccessFixtures::audits('deletion.accept_undone');
    expect($audits)->toHaveCount(1)
        ->and($audits[0]->subject_id)->toBe($own->id)
        ->and($audits[0]->reason)->toBe('number_returned')
        ->and(AccessFixtures::texts($old, 'accounts.deletion_accept_undone'))->toHaveCount(1)
        ->and(AccessFixtures::notices($this->user, 'accounts.deletion_accept_undone'))->toBe(1);
})->with(['the owner still holds the family' => [false], 'the family was given to the stranger' => [true]]);

it('leaves the owner switched off when another adult in use stays, and makes them no holder', function (bool $given): void {
    ['group' => $group, 'old' => $old, 'strangerRow' => $row] = soTakenOver();
    [$nasrin] = soLetIn($group, $this->user, 'Nasrin', '9 days');
    $child = PeopleFixtures::dependant($group);
    if ($given) {
        soGiveTo($group, $row);
    }
    $own = soOlder();
    $before = $own->getRawOriginal();
    $request = soWayBack($this->user->refresh(), $old);

    $said = soApproveOnPage($request);
    soChecked();

    expect($this->user->refresh()->status)->toBe('closed')
        ->and($own->refresh()->getRawOriginal())->toBe($before)
        ->and($row->refresh()->left_at)->not->toBeNull()
        // Nobody who is switched off is GIVEN a family; one they held before stays theirs.
        ->and($group->refresh()->holder_user_id)->toBe($given ? $nasrin->id : $this->user->id)
        ->and(FamilyMember::query()->where('person_id', $this->person->id)->whereNull('left_at')->sole()->member_role)->toBe($given ? 'adult' : 'holder')
        ->and($child->refresh()->deleted_at)->toBeNull()
        ->and(AccessFixtures::audits('deletion.accept_undone'))->toBe([])
        ->and($said)->toBe(__('accounts.phone_move.toast.returned_off', [], 'en'))
        ->and($said)->toContain('switched off');
})->with(['the owner still holds the family' => [false], 'the family was given to the stranger' => [true]]);

it('gives the family of an owner who stays switched off to an adult who looks after the dependants already', function (): void {
    ['group' => $group, 'old' => $old, 'strangerRow' => $row] = soTakenOver();
    [, , $longest] = soLetIn($group, $this->user, 'Karima', '15 days');
    $longest->forceFill(['can_manage_dependants' => false])->save();
    [$nasrin] = soLetIn($group, $this->user, 'Nasrin', '9 days');
    PeopleFixtures::dependant($group);
    soGiveTo($group, $row);
    soOlder();

    soApprove(soWayBack($this->user->refresh(), $old));
    soChecked();

    expect($group->refresh()->holder_user_id)->toBe($nasrin->id)
        ->and($longest->refresh()->can_manage_dependants)->toBeFalse()
        ->and($longest->left_at)->toBeNull();
});

it('counts no adult who could not keep the dependants: one without the right, locked, or with an open number move', function (string $case): void {
    ['group' => $group, 'old' => $old] = soTakenOver();
    [$nasrin, , $theirs] = soLetIn($group, $this->user, 'Nasrin', '9 days');
    PeopleFixtures::dependant($group);
    $own = soOlder();
    $request = soWayBack($this->user->refresh(), $old);
    match ($case) {
        'without the right' => $theirs->forceFill(['can_manage_dependants' => false])->save(),
        'locked' => DB::table('users')->where('id', $nasrin->id)->update(['status' => 'locked']),
        default => PhoneChangeRequest::factory()->support()->create(['user_id' => $nasrin->id]),
    };

    soApprove($request);
    soChecked();

    expect($this->user->refresh()->status)->toBe('active')->and($own->refresh()->status)->toBe('in_progress');
})->with(['without the right', 'locked', 'an open number move']);

it('closes a family without dependants when its owner stays switched off and nobody else is left', function (): void {
    ['group' => $group, 'old' => $old, 'stranger' => $stranger, 'strangerRow' => $row] = soTakenOver();
    soGiveTo($group, $row);
    $own = soOlder();

    soApprove(soWayBack($this->user->refresh(), $old));
    soChecked();

    expect($this->user->refresh()->status)->toBe('closed')
        ->and($own->refresh()->status)->toBe('switched_off')
        ->and(FamilyMember::query()->where('family_group_id', $group->id)->whereNull('left_at')->count())->toBe(0)
        ->and($stranger->refresh()->status)->toBe('active');
});

it('takes back a deletion asked by an adult the thief let in, and tells it to who is left', function (string $status): void {
    ['group' => $group, 'old' => $old, 'stranger' => $stranger] = soTakenOver();
    [$nasrin] = soLetIn($group, $this->user, 'Nasrin', '9 days');
    $child = PeopleFixtures::dependant($group);
    $second = PeopleFixtures::dependant($group, 'Rafi');
    $at = ['created_at' => CarbonImmutable::now()->subDay()];
    $asked = $status === 'switched_off' ? DeletionFixtures::off($child, $stranger, $at) : DeletionFixtures::asked($child, $stranger, $at + ['status' => $status]);
    // Asked by somebody who was there before the move: theirs to decide.
    $theirs = DeletionFixtures::asked($second, $nasrin, $at);

    soApprove(soWayBack($this->user->refresh(), $old));
    soChecked();

    expect($asked->refresh()->status)->toBe('cancelled')
        ->and($theirs->refresh()->status)->toBe('in_progress')
        ->and(app(SwitchedOff::class)->isOff($child->id))->toBeFalse()
        ->and(array_column(AccessFixtures::audits('data_request.cancelled'), 'reason'))->toBe(['number_returned']);
    $kept = $status === 'switched_off' ? 1 : 0;
    expect(AccessFixtures::notices($this->user, 'accounts.dependant_deletion_kept'))->toBe($kept)
        ->and(AccessFixtures::notices($nasrin, 'accounts.dependant_deletion_kept'))->toBe($kept)
        // Out of the family: no name of the child, and no "see your requests" for one they can see no more.
        ->and(AccessFixtures::notices($stranger, 'accounts.dependant_deletion_kept'))->toBe(0)
        ->and(AccessFixtures::notices($stranger, 'accounts.data_request_updated'))->toBe(0)
        ->and(AccessFixtures::notices($stranger, 'accounts.data_request_closed'))->toBe(1);
})->with(['switched_off', 'received', 'in_progress']);

it('tells the return of a child to nobody who goes with the wrong move', function (): void {
    ['group' => $group, 'old' => $old, 'stranger' => $stranger] = soTakenOver();
    $child = PeopleFixtures::dependant($group);
    // Asked with the account itself, by whoever had it.
    $asked = soOff($child, $this->user, ['created_at' => CarbonImmutable::now()->subDay()]);

    soApprove(soWayBack($this->user->refresh(), $old));

    expect($asked->refresh()->status)->toBe('cancelled')
        ->and(AccessFixtures::notices($this->user, 'accounts.dependant_deletion_kept'))->toBe(1)
        ->and(AccessFixtures::notices($stranger, 'accounts.dependant_deletion_kept'))->toBe(0);
});

it('asks staff to settle it first when the only adult left in a family the owner is out of is switched off', function (): void {
    ['group' => $group, 'old' => $old, 'strangerRow' => $row] = soTakenOver();
    [$nasrin, $nasrinPerson, $theirs] = soLetIn($group, $this->user, 'Nasrin', '9 days');
    PeopleFixtures::dependant($group);
    soGiveTo($group, $theirs);
    app(LeaveFamily::class)->handle($this->user, $group->id);
    // The stranger is the other adult in use, so the database allows it.
    DeletionFixtures::off($nasrinPerson, $nasrin);
    $request = soWayBack($this->user->refresh(), $old);

    expect(AccessFixtures::problem(fn () => soApprove($request)))->toBe('phone_move_heir_switched_off')
        ->and($this->user->refresh()->status)->toBe('locked')
        ->and($row->refresh()->left_at)->toBeNull()
        ->and($request->refresh()->status)->toBe('verified');
    foreach (['en' => 'switched off', 'bn' => 'বন্ধ'] as $locale => $word) {
        expect(__('accounts_errors.phone_move_heir_switched_off', [], $locale))->toContain($word);
    }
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
        expect(AccessFixtures::problem(fn () => soApprove($request)))->toBe('phone_move_heir_switched_off')
            ->and($second->refresh()->holder_user_id)->toBe($holder->id)
            ->and($holder->refresh()->status)->toBe('locked');
    }
    expect(FamilyMember::query()->where('person_id', $this->person->id)->sole()->member_role)->toBe('adult');
})->with(['an adult in use stays too' => true, 'nobody else stays' => false]);
