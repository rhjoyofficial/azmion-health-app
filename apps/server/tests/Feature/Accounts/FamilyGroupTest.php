<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\Accounts\Actions\Family\CreateFamilyGroup;
use App\Modules\Accounts\Actions\Family\RenameFamilyGroup;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decisions 11 and 12: a patient holds at most one family group, made with its holder member row in one
 * transaction; the family page names the people of each group the viewer belongs to and no record of another adult
 * (RL-04). The two-connection races are AccountsRaceTest's.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** One group of the family page, by its id. @return array<string, mixed> */
function famGroupOf(array $props, string $groupId): array
{
    return collect($props['groups'])->firstWhere('groupId', $groupId);
}

/** One member row of a group of the family page. @return array<string, mixed> */
function famMemberOf(array $group, string $personId): array
{
    return collect($group['members'])->firstWhere('personId', $personId);
}

it('makes a group with its holder row, the snapshot of the limit and an audit row', function (): void {
    app(SettingsService::class)->asSystem()->set('family.max_members', 5, SettingScope::global(), 'Test');
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);

    PeopleFixtures::form('post', '/app/family', ['name' => '  The   Alis '], '/app/family')->assertStatus(303)->assertSessionHasNoErrors();

    $group = FamilyGroup::query()->sole();
    $holder = FamilyMember::query()->sole();
    expect($group->only(['name', 'max_members_snapshot', 'holder_user_id', 'holder_member_id']))
        ->toBe(['name' => 'The Alis', 'max_members_snapshot' => 5, 'holder_user_id' => $user->id, 'holder_member_id' => $holder->id])
        ->and($holder->only(['family_group_id', 'person_id', 'member_role', 'can_manage_dependants', 'left_at']))
        ->toBe(['family_group_id' => $group->id, 'person_id' => $person->id, 'member_role' => 'holder', 'can_manage_dependants' => true, 'left_at' => null])
        ->and(AccessFixtures::audits('family_group.created'))->toHaveCount(1);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
});

it('names the group after the holder when no name is given, in the language asked for', function (string $locale, string $name): void {
    [$user] = PeopleFixtures::patient('Karim Ali');
    app()->setLocale($locale);

    expect(app(CreateFamilyGroup::class)->handle($user)->name)->toBe($name);
})->with([['en', "Karim's family"], ['bn', 'Karim-এর পরিবার']]);

it('keeps a made-up name inside 60 letters', function (): void {
    [$user] = PeopleFixtures::patient(str_repeat('ক', 90));

    expect(mb_strlen(app(CreateFamilyGroup::class)->handle($user)->name))->toBe(60);
});

it('refuses a wrong name on its field', function (mixed $name): void {
    [$user] = PeopleFixtures::patient();
    PeopleFixtures::web($user);

    $answer = PeopleFixtures::form('post', '/app/family', ['name' => $name], '/app/family');

    expect(array_keys(PeopleFixtures::errors($answer)))->toBe(['name'])->and(FamilyGroup::query()->count())->toBe(0);
})->with(['empty' => [' '], 'missing' => [null], '61 letters' => [str_repeat('a', 61)], 'a list' => [['x']]]);

it('refuses a second group of one\'s own; an adult of another group may still make one', function (): void {
    [$user, $person] = PeopleFixtures::patient('Karim Ali');
    [, $friend] = PeopleFixtures::patient('Friend');
    PeopleFixtures::adult(PeopleFixtures::group($friend), $person);
    PeopleFixtures::web($user);

    PeopleFixtures::form('post', '/app/family', ['name' => 'Mine'], '/app/family')->assertSessionHasNoErrors();
    $again = PeopleFixtures::form('post', '/app/family', ['name' => 'Second'], '/app/family');

    expect(PeopleFixtures::errors($again))->toBe(['form' => __('accounts_errors.already_holds_family')])
        ->and(FamilyGroup::query()->pluck('name')->sort()->values()->all())->not->toContain('Second')
        ->and(FamilyMember::query()->where('person_id', $person->id)->where('member_role', 'holder')->count())->toBe(1);
});

it('lets a former holder of a dissolved group make a new one', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::group($person);
    FamilyMember::query()->update(['left_at' => CarbonImmutable::now()]);

    expect(app(CreateFamilyGroup::class)->handle($user)->holder_user_id)->toBe($user->id);
});

it('renames a group: the holder only, 1 to 60 letters, audited, nothing written for the same name', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [$other, $adult] = PeopleFixtures::patient('Adult');
    $group = PeopleFixtures::group($person);
    PeopleFixtures::adult($group, $adult);
    $rename = app(RenameFamilyGroup::class);

    $rename->handle($user, $group->id, 'Home');
    $rename->handle($user, $group->id, 'Home');

    expect($group->refresh()->name)->toBe('Home')->and(AccessFixtures::audits('family_group.renamed'))->toHaveCount(1)
        ->and(fn () => $rename->handle($other, $group->id, 'Mine'))->toThrow(NotFoundHttpException::class)
        ->and(fn () => $rename->handle($user, $group->id, str_repeat('a', 61)))->toThrow(InvalidArgumentException::class)
        ->and($group->refresh()->name)->toBe('Home');
});

it('opens the family page before the first group with the first-group links', function (): void {
    [$user] = PeopleFixtures::patient();
    PeopleFixtures::web($user);

    [$component, $props] = PeopleFixtures::page('/app/family');

    expect($component)->toBe('patient/account/family')
        ->and(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['groups'])->toBe([])
        ->and($props['actions'])->toBe([
            'create' => '/app/family', 'addDependant' => '/app/family/dependants/new', 'inviteAdult' => '/app/family/invite', 'invitations' => '/app/invitations',
        ]);
});

it('shows the holder each member with what may be done, the waiting invitations and the removed dependants', function (): void {
    [$user, $person] = PeopleFixtures::patient('Karim Ali');
    [, $adult] = PeopleFixtures::patient('Salma Ali');
    $group = PeopleFixtures::group($person, max: 6);
    $adultRow = PeopleFixtures::adult($group, $adult);
    $child = PeopleFixtures::dependant($group, 'Tuni');
    $gone = PeopleFixtures::dependant($group, 'Rafi', relationship: 'son');
    // Everyone was in the family before Rafi was removed: only who managed them then sees them in the list of removed people.
    FamilyMember::query()->where('family_group_id', $group->id)->update(['joined_at' => CarbonImmutable::now()->subDays(30)]);
    FamilyMember::query()->where('person_id', $gone->id)->update(['left_at' => CarbonImmutable::now()->subDays(2)]);
    DB::table('persons')->where('id', $gone->id)->update(['deleted_at' => CarbonImmutable::now()->subDays(2)]);
    $invitation = AccountInvitation::factory()->familyAdult()->create([
        'family_group_id' => $group->id, 'invited_by' => $user->id, 'phone_last3' => '321', 'relationship' => 'sibling',
        'phone_hash' => BlindIndex::of(BlindIndex::PHONE, '+8801711000321'), 'expires_at' => CarbonImmutable::now()->addDays(7),
    ]);
    PeopleFixtures::web($user);

    // The consent given with the add form: nothing is due (decision 50).
    FlowsFixtures::consent($user, $child->id);

    [$component, $props] = PeopleFixtures::page('/app/family');
    $view = famGroupOf($props, $group->id);

    expect(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['actions']['addDependant'])->toBeNull()
        ->and($props['actions']['inviteAdult'])->toBeNull()
        ->and($view['viewerRole'])->toBe('holder')
        ->and($view['canManageDependants'])->toBeTrue()
        ->and($view['maxMembers'])->toBe(6)
        ->and($view['memberCount'])->toBe(4)
        ->and(array_column($view['members'], 'name'))->toBe(['Karim Ali', 'Salma Ali', 'Tuni'])
        ->and($view['actions'])->toBe([
            'leave' => "/app/family/{$group->id}/members/{$group->holder_member_id}",
            'addDependant' => "/app/family/{$group->id}/dependants/new",
            'inviteAdult' => '/app/family/invite',
        ])
        ->and(famMemberOf($view, $person->id))->toMatchArray(['isMe' => true, 'url' => "/app/people/{$person->id}", 'removeUrl' => null, 'makeHolderUrl' => null])
        ->and(famMemberOf($view, $adult->id))->toMatchArray([
            'role' => 'adult', 'isMe' => false, 'url' => null,
            'removeUrl' => "/app/family/{$group->id}/members/{$adultRow->id}", 'makeHolderUrl' => "/app/family/{$group->id}/holder",
        ])
        ->and(famMemberOf($view, $child->id))->toMatchArray([
            'role' => 'dependant', 'relationship' => 'daughter', 'url' => "/app/people/{$child->id}", 'makeHolderUrl' => null,
            'removeUrl' => "/app/family/{$group->id}/dependants/{$child->id}", 'consentNeeded' => false, 'ownAccountOffered' => false, 'consentUrl' => null,
        ])
        ->and($view['pendingInvitations'])->toHaveCount(1)
        ->and($view['pendingInvitations'][0])->toMatchArray([
            'invitationId' => $invitation->id, 'phoneMasked' => '*******321', 'relationship' => 'sibling',
            'cancelUrl' => "/app/family/{$group->id}/invitations/{$invitation->id}",
        ])
        ->and($view['removed'])->toHaveCount(1)
        ->and($view['removed'][0])->toMatchArray([
            'personId' => $gone->id, 'name' => 'Rafi', 'restoreUntil' => '2027-02-12',
            'restoreUrl' => "/app/family/{$group->id}/dependants/{$gone->id}/restore",
        ])
        ->and($view['lastAdultWithDependants'])->toBeFalse();
});

it('gives another adult no holder action, no invitation list and no link to a person they may not open', function (bool $manages): void {
    [, $person] = PeopleFixtures::patient('Karim Ali');
    [$other, $adult] = PeopleFixtures::patient('Salma Ali');
    $group = PeopleFixtures::group($person);
    $child = PeopleFixtures::dependant($group);
    $mine = PeopleFixtures::adult($group, $adult, $manages);
    AccountInvitation::factory()->familyAdult()->create(['family_group_id' => $group->id, 'expires_at' => CarbonImmutable::now()->addDays(7)]);
    PeopleFixtures::web($other);

    [$component, $props] = PeopleFixtures::page('/app/family');
    $view = famGroupOf($props, $group->id);

    expect(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['actions']['addDependant'])->toBe('/app/family/dependants/new')
        ->and($view['viewerRole'])->toBe('adult')
        ->and($view['canManageDependants'])->toBe($manages)
        ->and($view['pendingInvitations'])->toBe([])
        ->and($view['memberCount'])->toBe(4)
        ->and($view['actions'])->toBe([
            'leave' => "/app/family/{$group->id}/members/{$mine->id}",
            'addDependant' => $manages ? "/app/family/{$group->id}/dependants/new" : null,
            'inviteAdult' => null,
        ])
        ->and(famMemberOf($view, $person->id))->toMatchArray(['url' => null, 'removeUrl' => null, 'makeHolderUrl' => null])
        ->and(famMemberOf($view, $child->id)['url'])->toBe($manages ? "/app/people/{$child->id}" : null)
        ->and(famMemberOf($view, $child->id)['removeUrl'])->toBe($manages ? "/app/family/{$group->id}/dependants/{$child->id}" : null);
})->with(['managing' => [true], 'not managing' => [false]]);

it('links another adult only when they gave the viewer the profile scope', function (string $scope, bool $linked): void {
    [$user, $person] = PeopleFixtures::patient('Karim Ali');
    [, $adult] = PeopleFixtures::patient('Salma Ali');
    $group = PeopleFixtures::group($person);
    PeopleFixtures::adult($group, $adult);
    PeopleFixtures::share($adult, $user, [$scope]);
    PeopleFixtures::web($user);

    [, $props] = PeopleFixtures::page('/app/family');

    expect(famMemberOf(famGroupOf($props, $group->id), $adult->id)['url'])->toBe($linked ? "/app/people/{$adult->id}" : null);
    PeopleFixtures::visit("/app/people/{$adult->id}")->assertStatus($linked ? 200 : 404);
})->with([['profile', true], ['prescriptions', false]]);

it('offers no add and no invite in a full group, a pending invitation counted, an expired one not', function (int $days, bool $full): void {
    [$user, $person] = PeopleFixtures::patient();
    $group = PeopleFixtures::group($person, max: 2);
    AccountInvitation::factory()->familyAdult()->create([
        'family_group_id' => $group->id, 'expires_at' => CarbonImmutable::now()->addDays($days), 'created_at' => CarbonImmutable::now()->subDays(8),
    ]);
    PeopleFixtures::web($user);

    [, $props] = PeopleFixtures::page('/app/family');
    $view = famGroupOf($props, $group->id);

    expect($view['memberCount'])->toBe($full ? 2 : 1)
        ->and($view['actions']['addDependant'] === null)->toBe($full)
        ->and($view['actions']['inviteAdult'] === null)->toBe($full)
        ->and($view['pendingInvitations'])->toHaveCount($full ? 1 : 0);
})->with([[3, true], [-1, false]]);

it('says when the viewer is the last adult with dependants, and gives no leave link', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $group = PeopleFixtures::group($person);
    PeopleFixtures::dependant($group);
    PeopleFixtures::web($user);

    [, $props] = PeopleFixtures::page('/app/family');

    expect(famGroupOf($props, $group->id)['lastAdultWithDependants'])->toBeTrue()
        ->and(famGroupOf($props, $group->id)['actions']['leave'])->toBeNull();
});

it('never lists a group the viewer left or never joined, and nobody who left', function (): void {
    [$user, $person] = PeopleFixtures::patient('Karim Ali');
    [, $other] = PeopleFixtures::patient('Other');
    $foreign = PeopleFixtures::group($other);
    $left = PeopleFixtures::adult($foreign, $person);
    $left->forceFill(['left_at' => CarbonImmutable::now()])->save();
    PeopleFixtures::web($user);

    [, $props] = PeopleFixtures::page('/app/family');
    expect($props['groups'])->toBe([]);

    [, $third] = PeopleFixtures::patient('Third');
    $group = PeopleFixtures::group($person);
    PeopleFixtures::adult($group, $third)->forceFill(['left_at' => CarbonImmutable::now()])->save();
    [, $props] = PeopleFixtures::page('/app/family');
    expect(array_column($props['groups'][0]['members'], 'name'))->toBe(['Karim Ali']);
});

it('reads the family page in the same number of queries for one group or three (no N+1)', function (): void {
    [$user, $person] = PeopleFixtures::patient('Karim Ali');
    $group = PeopleFixtures::group($person);
    PeopleFixtures::dependant($group);
    PeopleFixtures::web($user);
    $count = function (): int {
        // A visit first: the fixtures change roles, and the next request then reads the permission cache again.
        PeopleFixtures::page('/app/family');
        DB::flushQueryLog();
        DB::enableQueryLog();
        PeopleFixtures::page('/app/family');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $one = $count();

    foreach (['Second', 'Third'] as $name) {
        [, $holder] = PeopleFixtures::patient($name);
        $more = PeopleFixtures::group($holder);
        PeopleFixtures::adult($more, $person);
        PeopleFixtures::dependant($more, "{$name} child");
        PeopleFixtures::dependant($more, "{$name} parent", '1950-01-01', 'mother');
    }

    expect($count())->toBe($one);
});

it('gives the app its families and makes one (POST /families, GET /families/mine)', function (): void {
    [$user, $person] = PeopleFixtures::patient('Karim Ali');
    $headers = PeopleFixtures::app($user);

    $made = PeopleFixtures::api('POST', '/api/v1/families', ['name' => 'Home'], $headers)->assertCreated()->json();
    PeopleFixtures::api('POST', '/api/v1/families', ['name' => 'Again'], $headers)->assertConflict()->assertJsonPath('code', 'already_holds_family');
    PeopleFixtures::dependant(FamilyGroup::query()->findOrFail($made['id']), 'Tuni');

    $mine = PeopleFixtures::api('GET', '/api/v1/families/mine', [], $headers)->assertOk()->json();
    expect($made['name'])->toBe('Home')
        ->and($mine['data'])->toHaveCount(1)
        ->and($mine['data'][0])->toMatchArray(['id' => $made['id'], 'name' => 'Home', 'role' => 'holder', 'can_manage_dependants' => true, 'member_count' => 2])
        ->and(array_column($mine['data'][0]['members'], 'name'))->toBe(['Karim Ali', 'Tuni'])
        ->and($mine['data'][0]['members'][0]['person_id'])->toBe($person->id);
});

it('is closed to guests', function (): void {
    $this->get('/app/family')->assertRedirect('/app/sign-in');
    $this->postJson('/api/v1/families', ['name' => 'x'])->assertUnauthorized();
});

it('reads three groups in as many queries as one, the permission cache warm both times', function (): void {
    [$user, $person] = PeopleFixtures::patient('Karim Ali');
    PeopleFixtures::dependant(PeopleFixtures::group($person));
    PeopleFixtures::web($user);
    $count = function (): int {
        PeopleFixtures::page('/app/family');
        DB::flushQueryLog();
        DB::enableQueryLog();
        PeopleFixtures::page('/app/family');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $one = $count();
    foreach (['Second', 'Third'] as $name) {
        [, $holder] = PeopleFixtures::patient($name);
        $more = PeopleFixtures::group($holder);
        PeopleFixtures::adult($more, $person);
        PeopleFixtures::dependant($more, "{$name} child");
    }

    expect($count())->toBe($one);
});
