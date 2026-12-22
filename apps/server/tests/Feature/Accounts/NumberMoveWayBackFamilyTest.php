<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\Family\LeaveFamily;
use App\Modules\Accounts\Actions\Family\RemoveDependant;
use App\Modules\Accounts\Actions\Family\TransferHolder;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\Scope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\AdminPagesContract;
use Tests\Support\ContentFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\SettingsFixtures;

/*
 * plan-WP-08 decision 37, the way back, point 9: whoever the account let into a family since the wrong move goes with it.
 * Rahima holds a family with a child, Tuni, and an adult who was there before. The account was moved away an hour ago.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->checker = AccessFixtures::staff(['OPS'], 'Ops Checker');
    $this->admin = AccessFixtures::staff(['ADM'], 'Admin One');
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->old = (string) $this->user->phone_enc;
    $this->group = PeopleFixtures::group($this->person);
    $this->before = $this->clock->now()->subDays(3);
    $this->since = $this->clock->now()->subMinutes(30);
    DB::table('family_members')->where('family_group_id', $this->group->id)->update(['joined_at' => $this->before->subDay()]);
    [$this->older, $this->olderRow] = familyLetIn($this->group, $this->user, 'Older Adult', $this->before);
    $this->tuni = PeopleFixtures::dependant($this->group);
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** An adult who accepted $by's invitation, sent at $sent and accepted at $joined. @return array{0: User, 1: FamilyMember} */
function familyLetIn(FamilyGroup $group, User $by, string $name, CarbonImmutable $sent, ?CarbonImmutable $joined = null): array
{
    [$user, $person] = PeopleFixtures::patient($name);
    $joined ??= $sent;
    AccountInvitation::factory()->create([
        'family_group_id' => $group->id, 'invited_by' => $by->id, 'phone_hash' => $user->phone_hash, 'status' => 'accepted', 'accepted_user_id' => $user->id,
        'responded_at' => $joined, 'created_at' => $sent, 'expires_at' => $sent->addDays(7),
    ]);
    $row = FamilyMember::factory()->adult()->create(['family_group_id' => $group->id, 'person_id' => $person->id, 'joined_at' => $joined]);
    PeopleFixtures::sync($person);

    return [$user, $row];
}

/** The account is locked for its old number, whose holder asks for it back, and a first person checked it. */
function familyWayBack(User $user, string $old, User $checker): PhoneChangeRequest
{
    MoveFixtures::wrongMove($user);
    MoveFixtures::wayBack($user, $old);
    $request = PhoneChangeRequest::query()->where('user_id', $user->id)->where('returns', true)->sole();
    MoveFixtures::age($request->id, 72);
    MoveFixtures::check($checker, $request->id);

    return $request->refresh();
}

function familyApprove(PhoneChangeRequest $request, User $admin): ?string
{
    AccessFixtures::signIn($admin);

    return AccessFixtures::problem(fn () => MoveFixtures::approve($admin, $request->id));
}

function familyBasis(User $user, Person $person): ?string
{
    app(PersonAccess::class)->forget();

    return app(PersonAccess::class)->basis($user->refresh(), $person->id, Scope::Manage)?->value;
}

function familyHolds(User $user, string $role): bool
{
    return DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_roles.user_id', $user->id)
        ->where('roles.code', $role)->whereNull('user_roles.revoked_at')->exists();
}

/** @return array{0: list<array<string, mixed>>, 1: array<string, mixed>} what the staff page says has changed since the move, and all its props */
function familyPage(PhoneChangeRequest $request, User $admin): array
{
    AccessFixtures::signIn($admin);
    $answer = test()->withHeaders(SettingsFixtures::inertia())->get('/admin/phone-moves/'.$request->id)->assertOk();
    test()->flushHeaders();
    $props = array_intersect_key($answer->json('props'), array_flip(['move', 'viewerIsChecker', 'actions']));
    expect(AdminPagesContract::mismatches('admin/accounts/phone-move', $props))->toBe([]);

    return [$props['move']['firstMove']['changedSince'], $props];
}

it('takes out the adult let in since the move, with all they had and gave, and touches nobody who was there before', function (): void {
    [$added, $row] = familyLetIn($this->group, $this->user, 'New Adult', $this->since);
    // Asked by the owner before the move, and accepted only after it: the owner's own choice.
    [$asked, $askedRow] = familyLetIn($this->group, $this->user, 'Asked Before', $this->before, $this->since);
    [$friend] = PeopleFixtures::patient('A Friend');
    [$nurse] = PeopleFixtures::patient('Old Nurse');
    $given = function (User $by, User $to, CarbonImmutable $at): array {
        $link = CaregiverLink::factory()->active()->create(['person_id' => $this->tuni->id, 'caregiver_user_id' => $to->id, 'invited_by' => $by->id, 'created_at' => $at]);

        return [$link, AccessGrant::factory()->create(['person_id' => $this->tuni->id, 'grantee_id' => $to->id, 'granted_by' => $by->id, 'source' => 'caregiver_link', 'caregiver_link_id' => $link->id, 'created_at' => $at])];
    };
    $new = $given($added, $friend, $this->since->addMinutes(5));
    $kept = $given($this->older, $nurse, $this->since->addMinutes(5));
    PeopleFixtures::sync(Person::query()->where('user_id', $friend->id)->sole());
    $waiting = AccountInvitation::factory()->caregiver()->create(['person_id' => $this->tuni->id, 'invited_by' => $added->id]);
    PeopleFixtures::share($this->person, $added, ['prescriptions']);
    expect(familyBasis($added, $this->tuni))->not->toBeNull()->and(familyHolds($added, 'FAD'))->toBeTrue()->and(familyHolds($friend, 'CG'))->toBeTrue();

    $request = familyWayBack($this->user, $this->old, $this->checker);
    expect(familyApprove($request, $this->admin))->toBeNull();

    expect($row->refresh()->left_at)->not->toBeNull()
        ->and(familyBasis($added, $this->tuni))->toBeNull()
        ->and(familyHolds($added, 'FAD'))->toBeFalse()
        ->and($new[0]->refresh()->status)->toBe('revoked')
        ->and($new[1]->refresh()->revoked_at)->not->toBeNull()
        ->and(familyHolds($friend, 'CG'))->toBeFalse()
        ->and($waiting->refresh()->status)->toBe('cancelled')
        ->and(AccessGrant::query()->where('person_id', $this->person->id)->where('grantee_id', $added->id)->whereNull('revoked_at')->count())->toBe(0);
    $audits = AccessFixtures::audits('family_member.removed');
    expect($audits)->toHaveCount(1)
        ->and($audits[0]->subject_id)->toBe($row->id)
        ->and($audits[0]->reason)->toBe('number_returned')
        ->and($audits[0]->actor_user_id)->toBe($this->admin->id);

    foreach ([[$this->older, $this->olderRow], [$asked, $askedRow]] as [$stays, $theirs]) {
        expect($theirs->refresh()->left_at)->toBeNull()
            ->and(familyBasis($stays, $this->tuni))->not->toBeNull()
            ->and(familyHolds($stays, 'FAD'))->toBeTrue();
    }
    expect($kept[0]->refresh()->status)->toBe('active')
        ->and($kept[1]->refresh()->revoked_at)->toBeNull()
        ->and($this->group->refresh()->holder_user_id)->toBe($this->user->id)
        ->and(familyBasis($this->user, $this->tuni))->not->toBeNull()
        ->and(familyPage($request, $this->admin)[0])->toBe([]);
});

it('gives the holder\'s place back when it went to such an adult, and takes out whom that adult let in', function (string $account): void {
    [$added, $row] = familyLetIn($this->group, $this->user, 'New Adult', $this->since);
    PeopleFixtures::web($this->user, stepUp: true);
    app(TransferHolder::class)->handle($this->user, $this->group->id, $row->id);
    [$second, $secondRow] = familyLetIn($this->group, $added, 'Let In By Them', $this->since->addMinutes(5));
    if ($account !== 'still in it') {
        app(LeaveFamily::class)->handle($this->user, $this->group->id);
    }
    if ($account === 'left, and the family full') {
        DB::table('family_groups')->where('id', $this->group->id)->update(['max_members_snapshot' => DB::table('family_members')->where('family_group_id', $this->group->id)->whereNull('left_at')->count()]);
    } else {
        $waiting = AccountInvitation::factory()->create(['family_group_id' => $this->group->id, 'invited_by' => $added->id]);
    }

    $request = familyWayBack($this->user, $this->old, $this->checker);
    expect(familyApprove($request, $this->admin))->toBeNull();

    $mine = FamilyMember::query()->where('family_group_id', $this->group->id)->where('person_id', $this->person->id)->whereNull('left_at')->sole();
    expect($this->group->refresh()->holder_member_id)->toBe($mine->id)
        ->and($this->group->holder_user_id)->toBe($this->user->id)
        ->and($mine->member_role)->toBe('holder')
        ->and($row->refresh()->left_at)->not->toBeNull()
        ->and($secondRow->refresh()->left_at)->not->toBeNull()
        ->and(familyBasis($added, $this->tuni))->toBeNull()
        ->and(familyBasis($second, $this->tuni))->toBeNull()
        ->and(familyBasis($this->user, $this->tuni))->not->toBeNull()
        ->and($this->olderRow->refresh()->left_at)->toBeNull()
        ->and(array_column(AccessFixtures::audits('family_group.holder_transferred'), 'reason'))->toContain('number_returned')
        ->and(familyPage($request, $this->admin)[0])->toBe([]);
    if (isset($waiting)) {
        expect($waiting->refresh()->status)->toBe('cancelled');
    }
})->with(['still in it', 'left', 'left, and the family full']);

it('names to staff what it does not undo: a place given to an older member, a removed child, a family left', function (): void {
    $child = PeopleFixtures::dependant($this->group, 'Rafi');
    [$added] = familyLetIn($this->group, $this->user, 'New Adult', $this->since);
    PeopleFixtures::web($this->user, stepUp: true);
    app(RemoveDependant::class)->handle($this->user, $this->group->id, $child->id);
    app(TransferHolder::class)->handle($this->user, $this->group->id, $this->olderRow->id);
    app(LeaveFamily::class)->handle($this->user, $this->group->id);
    $request = familyWayBack($this->user, $this->old, $this->checker);
    // Before the decision and after it, the same three.
    $named = fn (): array => array_map(fn (array $change): array => [$change['what'], $change['familyName'], $change['name']], familyPage($request, $this->admin)[0]);
    $three = [['dependant_removed', $this->group->name, 'Rafi'], ['holder_given', $this->group->name, 'Older Adult'], ['family_left', $this->group->name, null]];
    expect($named())->toEqualCanonicalizing($three);

    AccessFixtures::signIn($this->admin);
    $this->post('/admin/phone-moves/'.$request->id.'/approve', MoveFixtures::approval($request->refresh()))
        ->assertStatus(303);
    expect(session('inertia.flash_data.toast.message'))->toBe('The number is back and the account is open. Some things changed since the move and were not undone: read them here and ask the owner.')
        ->and($named())->toEqualCanonicalizing($three)
        ->and($this->group->refresh()->holder_user_id)->toBe($this->older->id)
        ->and($child->refresh()->deleted_at)->not->toBeNull()
        ->and(familyBasis($added, $this->tuni))->toBeNull()
        ->and(familyBasis($this->older, $this->tuni))->not->toBeNull();
});

it('is not stopped by a second family the account has taken since: that one closes', function (): void {
    [$added, $row] = familyLetIn($this->group, $this->user, 'New Adult', $this->since);
    PeopleFixtures::web($this->user, stepUp: true);
    app(TransferHolder::class)->handle($this->user, $this->group->id, $row->id);
    $second = PeopleFixtures::group($this->person);
    DB::table('family_members')->where('family_group_id', $second->id)->update(['joined_at' => $this->since->addMinutes(10)]);
    $blocker = PeopleFixtures::dependant($second, 'Nobody');

    $request = familyWayBack($this->user, $this->old, $this->checker);
    expect(familyApprove($request, $this->admin))->toBeNull();

    expect($this->group->refresh()->holder_user_id)->toBe($this->user->id)
        ->and(familyBasis($added, $this->tuni))->toBeNull()
        ->and(FamilyMember::query()->where('family_group_id', $second->id)->whereNull('left_at')->count())->toBe(0)
        ->and($blocker->refresh()->deleted_at)->not->toBeNull()
        ->and(array_column(familyPage($request, $this->admin)[0], 'what'))->toEqualCanonicalizing(['family_left', 'dependant_removed']);
});

it('hands a second family to an adult who stays in it, and refuses with 409 while each of them holds one of their own', function (bool $free): void {
    [$added, $row] = familyLetIn($this->group, $this->user, 'New Adult', $this->since);
    PeopleFixtures::web($this->user, stepUp: true);
    app(TransferHolder::class)->handle($this->user, $this->group->id, $row->id);
    $second = PeopleFixtures::group($this->person);
    [$karima, $karimaPerson] = PeopleFixtures::patient('Karima Khatun');
    // Nobody the account let in: she came on somebody else's word.
    PeopleFixtures::adult($second, $karimaPerson);
    $child = PeopleFixtures::dependant($second, 'Mitu');
    if (! $free) {
        PeopleFixtures::group($karimaPerson);
    }

    $request = familyWayBack($this->user, $this->old, $this->checker);
    expect(familyApprove($request, $this->admin))->toBe($free ? null : 'phone_move_family_without_holder');

    // All of it or none of it.
    expect($request->refresh()->status)->toBe($free ? 'completed' : 'verified')
        ->and($this->user->refresh()->status)->toBe($free ? 'active' : 'locked')
        ->and($this->group->refresh()->holder_user_id)->toBe($free ? $this->user->id : $added->id)
        ->and($second->refresh()->holder_user_id)->toBe($free ? $karima->id : $this->user->id)
        ->and($child->refresh()->deleted_at)->toBeNull()
        ->and(familyBasis($karima, $child))->not->toBeNull();
    if ($free) {
        expect(array_map(fn (array $change): array => [$change['what'], $change['name']], familyPage($request, $this->admin)[0]))->toBe([['holder_given', 'Karima Khatun']]);
    } else {
        AccessFixtures::signIn($this->admin);
        $this->postJson('/admin/phone-moves/'.$request->id.'/approve', MoveFixtures::approval($request))->assertStatus(409)
            ->assertJsonPath('title', __('accounts_errors.phone_move_family_without_holder'));
        expect(__('accounts_errors.phone_move_family_without_holder'))->not->toBe('accounts_errors.phone_move_family_without_holder');
    }
})->with(['one is free' => [true], 'none is free' => [false]]);
