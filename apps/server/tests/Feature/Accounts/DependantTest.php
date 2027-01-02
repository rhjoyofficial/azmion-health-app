<?php

declare(strict_types=1);

use App\Core\DataRights\PersonDataRegistry;
use App\Core\DataRights\PersonRemovalCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Support\AuthProblem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\ActingFor;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 13 (with 11 and 50): a holder or managing adult adds a dependant of any age with the consent a
 * dependant cannot tick themselves, and removes one again. Adding without a group makes the group in the same
 * transaction. The restore is RemovedDependantTest's.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** The add form as the page posts it. */
function depForm(array $change = []): array
{
    return array_replace([
        'name' => 'Tuni', 'birth_date' => '01/05/2020', 'sex' => 'female', 'upazila_id' => AccountsFlowsFixtures::upazila(),
        'preferred_language' => 'bn', 'blood_group' => 'O+', 'relationship' => 'daughter',
        'ticks' => ['signup_required' => true, 'signup_optional' => false],
        'versions' => ['signup_required' => 1, 'signup_optional' => 1, 'dependant_permission' => 2],
        'declaration' => false,
    ], $change);
}

/** The consent rows of a person: key => [action, context, method, given by]. */
function depConsents(string $personId): array
{
    return DB::table('consent_records as r')->join('consent_documents as d', 'd.id', '=', 'r.consent_document_id')->where('r.person_id', $personId)
        ->orderBy('d.key')->get(['d.key', 'r.action', 'r.context', 'r.method', 'r.given_by_user_id'])
        ->mapWithKeys(fn (object $row): array => [$row->key => [$row->action, $row->context, $row->method, $row->given_by_user_id]])->all();
}

function depHasRole(User $user, string $code): bool
{
    return DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
        ->where('user_roles.user_id', $user->id)->whereNull('user_roles.revoked_at')->where('roles.code', $code)->exists();
}

function depNotices(User $user, string $key): int
{
    return DB::table('notifications')->where('user_id', $user->id)->where('template_key', $key)->count();
}

/** @return array{0: User, 1: Person, 2: FamilyGroup, 3: Person} the holder, their person, the group, a dependant */
function depFamily(): array
{
    [$user, $holder] = PeopleFixtures::patient('Karim Ali');
    $group = PeopleFixtures::group($holder);

    return [$user, $holder, $group, PeopleFixtures::dependant($group)];
}

it('takes no relation that the two ages do not allow', function (string $born, string $relationship, bool $fits): void {
    [$user, $person] = PeopleFixtures::patient('Karim Ali', '1990-04-12');
    $group = PeopleFixtures::group($person);
    PeopleFixtures::web($user);

    $answer = PeopleFixtures::form('post', "/app/family/{$group->id}/dependants", depForm(['birth_date' => $born, 'relationship' => $relationship, 'declaration' => true]));

    $fits ? $answer->assertSessionHasNoErrors() : $answer->assertSessionHasErrors(['relationship' => __('accounts_errors.relationship_age')]);
    expect(FamilyMember::query()->where('member_role', 'dependant')->count())->toBe($fits ? 1 : 0);
})->with([
    'a child as father' => ['01/05/2019', 'father', false], 'a child as mother' => ['01/05/2019', 'mother', false],
    'a child as grandparent' => ['01/05/2019', 'grandparent', false], 'a child as husband or wife' => ['01/05/2019', 'spouse', false],
    'a mother who is younger' => ['01/05/1995', 'mother', false], 'a son who is older' => ['01/05/1960', 'son', false],
    'born on the same day, a daughter' => ['12/04/1990', 'daughter', false],
    'a mother who is older' => ['01/05/1960', 'mother', true], 'a younger wife' => ['01/05/2000', 'spouse', true],
    'a sister of any age' => ['01/05/2019', 'sibling', true], 'an aunt' => ['01/05/1960', 'other', true], 'a grandchild' => ['01/05/2019', 'grandchild', true],
]);

it('asks the ages of the person and the holder, not of the adult who writes it down', function (): void {
    [, $holder] = PeopleFixtures::patient('Amena Begum', '1950-01-01');
    [$son, $sonPerson] = PeopleFixtures::patient('Karim Ali', '1990-04-12');
    $group = PeopleFixtures::group($holder);
    PeopleFixtures::adult($group, $sonPerson);
    PeopleFixtures::web($son);

    PeopleFixtures::form('post', "/app/family/{$group->id}/dependants", depForm(['birth_date' => '01/05/1970', 'relationship' => 'mother', 'declaration' => true, 'seen_by' => FamilyMember::query()->where('person_id', $holder->id)->pluck('id')->all()]))
        ->assertSessionHasErrors('relationship');
});

it('opens the add form of a group, and without a group the first-group form', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);

    [$component, $props] = PeopleFixtures::page('/app/family/dependants/new');
    expect($component)->toBe('patient/account/add-dependant')
        ->and(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['group'])->toBeNull()
        ->and(array_column($props['documents'], 'key'))->toBe(['signup_required', 'signup_optional'])
        ->and($props['declaration']['key'])->toBe('dependant_permission')
        ->and($props['ownAccountAge'])->toBe(16)
        ->and($props['actions'])->toBe(['submit' => '/app/family/dependants', 'back' => '/app/family']);

    $group = PeopleFixtures::group($person);
    [$component, $props] = PeopleFixtures::page("/app/family/{$group->id}/dependants/new");
    expect(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['group'])->toBe(['groupId' => $group->id, 'name' => $group->name])
        ->and($props['actions']['submit'])->toBe("/app/family/{$group->id}/dependants");
    PeopleFixtures::visit('/app/family/dependants/new')->assertRedirect("/app/family/{$group->id}/dependants/new");
});

it('adds a child: the person without a login, the member row, both consent rows, the role, the audit rows', function (): void {
    [$user, $holder] = PeopleFixtures::patient('Karim Ali');
    $group = PeopleFixtures::group($holder);
    PeopleFixtures::web($user);

    PeopleFixtures::form('post', "/app/family/{$group->id}/dependants", depForm(), "/app/family/{$group->id}/dependants/new")
        ->assertStatus(303)->assertRedirect('/app/family')->assertSessionHasNoErrors();

    $row = FamilyMember::query()->where('member_role', 'dependant')->sole();
    $child = Person::query()->findOrFail($row->person_id);
    expect($row->only(['family_group_id', 'relationship', 'can_manage_dependants', 'left_at']))
        ->toBe(['family_group_id' => $group->id, 'relationship' => 'daughter', 'can_manage_dependants' => false, 'left_at' => null])
        ->and($child->only(['user_id', 'display_name', 'sex', 'preferred_language', 'blood_group', 'created_by', 'completeness_pct']))->toBe([
            'user_id' => null, 'display_name' => 'Tuni', 'sex' => 'female', 'preferred_language' => 'bn', 'blood_group' => 'O+',
            'created_by' => $user->id, 'completeness_pct' => 100,
        ])
        ->and(CarbonImmutable::parse($child->birth_date)->format('Y-m-d'))->toBe('2020-05-01')
        ->and(depConsents($child->id))->toBe([
            'signup_optional' => ['withdrawn', 'dependant', 'in_app_tick', $user->id],
            'signup_required' => ['given', 'dependant', 'in_app_tick', $user->id],
        ])
        ->and(DB::table('consent_records')->where('person_id', $child->id)->whereNull('device_session_id')->count())->toBe(0)
        ->and(depHasRole($user, 'FAD'))->toBeTrue();
    ActingFor::assertAuditedActingFor($child->id, 'person.created');
    ActingFor::assertAuditedActingFor($child->id, 'family_member.added');
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    // The adult's own consent is untouched, and the child is on the family page with a link.
    [, $props] = PeopleFixtures::page('/app/family');
    expect(collect($props['groups'][0]['members'])->firstWhere('personId', $child->id)['url'])->toBe("/app/people/{$child->id}");
});

it('makes the group and adds the dependant in one go when the viewer holds none', function (): void {
    [$user, $person] = PeopleFixtures::patient('Karim Ali');
    PeopleFixtures::web($user);

    PeopleFixtures::form('post', '/app/family/dependants', depForm(), '/app/family/dependants/new')->assertRedirect('/app/family')->assertSessionHasNoErrors();

    $group = FamilyGroup::query()->sole();
    expect($group->holder_user_id)->toBe($user->id)
        ->and(FamilyMember::query()->where('family_group_id', $group->id)->pluck('member_role')->sort()->values()->all())->toBe(['dependant', 'holder'])
        ->and(depHasRole($user, 'FAD'))->toBeTrue();

    $again = PeopleFixtures::form('post', '/app/family/dependants', depForm(['name' => 'Rafi']), '/app/family/dependants/new');
    expect(PeopleFixtures::errors($again))->toBe(['form' => __('accounts_errors.already_holds_family')])
        ->and(Person::query()->where('display_name', 'Rafi')->count())->toBe(0)
        ->and(FamilyMember::query()->where('person_id', $person->id)->count())->toBe(1);
});

it('leaves no group behind when the first dependant is refused', function (): void {
    [$user] = PeopleFixtures::patient();
    PeopleFixtures::web($user);

    PeopleFixtures::form('post', '/app/family/dependants', depForm(['ticks' => ['signup_required' => false]]));

    expect(FamilyGroup::query()->count())->toBe(0)->and(Person::query()->count())->toBe(1);
});

it('asks for the declaration at the own-account age and over, and stores it only then', function (string $birth, bool $declared, bool $saved, bool $stored): void {
    [$user, $holder] = PeopleFixtures::patient();
    $group = PeopleFixtures::group($holder);
    PeopleFixtures::web($user);

    $answer = PeopleFixtures::form('post', "/app/family/{$group->id}/dependants", depForm(['birth_date' => $birth, 'relationship' => 'sibling', 'declaration' => $declared]));

    $person = Person::query()->whereNull('user_id')->first();
    expect($person !== null)->toBe($saved)
        ->and(array_keys(PeopleFixtures::errors($answer)))->toBe($saved ? [] : ['declaration']);
    if ($person !== null) {
        expect(array_key_exists('dependant_permission', depConsents($person->id)))->toBe($stored);
    }
})->with([
    'an elderly parent, declared' => ['01/02/1950', true, true, true],
    'an elderly parent, not declared' => ['01/02/1950', false, false, false],
    'exactly the age today' => ['15/01/2011', false, false, false],
    'one day younger' => ['16/01/2011', false, true, false],
    'a child, declared for nothing' => ['01/05/2020', true, true, false],
]);

describe('a grown-up dependant is seen by every adult of the family', function (): void {
    beforeEach(function (): void {
        [$this->user, $holder] = PeopleFixtures::patient('Karim Ali');
        $this->group = PeopleFixtures::group($holder);
        $this->wife = PeopleFixtures::adult($this->group, PeopleFixtures::patient('Salma Ali')[1]);
        PeopleFixtures::dependant($this->group, 'Tuni');
        PeopleFixtures::web($this->user);
        $this->add = fn (array $change = []) => PeopleFixtures::form('post', "/app/family/{$this->group->id}/dependants",
            depForm(['name' => 'Abdul Karim', 'birth_date' => '01/02/1950', 'relationship' => 'father', 'declaration' => true, ...$change]));
    });

    it('names them on the page, and keeps whose names stood there with the yes', function (): void {
        [$component, $props] = PeopleFixtures::page("/app/family/{$this->group->id}/dependants/new");
        expect(AccountsPagesContract::mismatches($component, $props))->toBe([])
            ->and($props['seenBy'])->toBe([['id' => $this->wife->id, 'name' => 'Salma Ali']])
            ->and(implode(' ', $props['declaration']['body']))->toContain('প্রত্যেক প্রাপ্তবয়স্ক');

        ($this->add)(['seen_by' => [$this->wife->id]])->assertSessionHasNoErrors();

        $father = Person::query()->where('display_name', 'Abdul Karim')->sole();
        $yes = DB::table('consent_records as r')->join('consent_documents as d', 'd.id', '=', 'r.consent_document_id')->where('r.person_id', $father->id)->where('d.key', 'dependant_permission')->value('r.id');
        $line = json_decode((string) DB::table('audit_logs')->where('subject_id', $yes)->where('action', 'consent.given')->value('after'), true);
        expect($line['seen_by'])->toBe([$this->wife->person_id]);
    });

    it('adds nobody when the names on the page were not all of them', function (array $seenBy): void {
        $answer = ($this->add)(['seen_by' => $seenBy]);

        expect(PeopleFixtures::errors($answer))->toBe(['declaration' => __('accounts_errors.family_changed')])
            ->and(Person::query()->where('display_name', 'Abdul Karim')->exists())->toBeFalse();
    })->with(['no name at all' => [[]], 'somebody else' => [['01a2d4b7-e262-7aba-8b32-dc4e1f37faab']]]);

    it('asks nothing of the kind for a child', function (): void {
        ($this->add)(['name' => 'Rafi', 'birth_date' => '01/05/2020', 'relationship' => 'son', 'declaration' => false])->assertSessionHasNoErrors();
        expect(Person::query()->where('display_name', 'Rafi')->exists())->toBeTrue();
    });

    it('names them when a new birth date makes a dependant a grown-up', function (): void {
        $tuni = Person::query()->where('display_name', 'Tuni')->sole();
        [$component, $props] = PeopleFixtures::page("/app/people/{$tuni->id}");
        expect(AccountsPagesContract::mismatches($component, $props))->toBe([])->and($props['seenBy'])->toBe([['id' => $this->wife->id, 'name' => 'Salma Ali']]);
        $save = fn (array $seenBy) => PeopleFixtures::form('put', "/app/people/{$tuni->id}/profile", ['birth_date' => '01/02/1950', 'version' => PeopleFixtures::version($tuni),
            'declaration' => true, 'versions' => ['dependant_permission' => 2], 'seen_by' => $seenBy]);

        expect(PeopleFixtures::errors($save([])))->toBe(['declaration' => __('accounts_errors.family_changed')]);
        $save([$this->wife->id])->assertSessionHasNoErrors();
        expect(depConsents($tuni->id))->toHaveKey('dependant_permission');
    });
});

it('refuses without the required tick or with the version of another text', function (array $change, string $field): void {
    [$user, $holder] = PeopleFixtures::patient();
    $group = PeopleFixtures::group($holder);
    PeopleFixtures::web($user);

    $answer = PeopleFixtures::form('post', "/app/family/{$group->id}/dependants", depForm($change));

    expect(array_keys(PeopleFixtures::errors($answer)))->toBe([$field])->and(Person::query()->whereNull('user_id')->count())->toBe(0);
})->with([
    'no tick 1' => [['ticks' => ['signup_required' => false, 'signup_optional' => true]], 'ticks'],
    'no ticks at all' => [['ticks' => null], 'ticks'],
    'an old version of tick 1' => [['versions' => ['signup_required' => 9, 'signup_optional' => 1]], 'versions'],
    'an old declaration' => [['birth_date' => '01/02/1950', 'declaration' => true, 'versions' => ['signup_required' => 1, 'signup_optional' => 1, 'dependant_permission' => 9]], 'versions'],
]);

it('refuses wrong fields, each on its own name', function (array $change, string $field): void {
    [$user, $holder] = PeopleFixtures::patient();
    $group = PeopleFixtures::group($holder);
    PeopleFixtures::web($user);

    $answer = PeopleFixtures::form('post', "/app/family/{$group->id}/dependants", depForm($change));

    expect(array_keys(PeopleFixtures::errors($answer)))->toBe([$field])->and(Person::query()->whereNull('user_id')->count())->toBe(0);
})->with([
    'no name' => [['name' => ''], 'name'],
    'digits in the name' => [['name' => 'Tuni 2'], 'name'],
    'birth date in the future' => [['birth_date' => '16/01/2027'], 'birth_date'],
    'no birth date' => [['birth_date' => ''], 'birth_date'],
    'no sex' => [['sex' => null], 'sex'],
    'no such upazila' => [['upazila_id' => '019fffff-0000-7000-8000-000000000000'], 'upazila_id'],
    'a relationship off the list' => [['relationship' => 'neighbour'], 'relationship'],
    'no relationship' => [['relationship' => null], 'relationship'],
]);

it('refuses a full group with family_full and leaves no person behind', function (): void {
    [$user, $holder] = PeopleFixtures::patient();
    $group = PeopleFixtures::group($holder, max: 2);
    PeopleFixtures::dependant($group);
    PeopleFixtures::web($user);

    $answer = PeopleFixtures::form('post', "/app/family/{$group->id}/dependants", depForm(['name' => 'One too many']));

    expect(PeopleFixtures::errors($answer))->toBe(['form' => __('accounts_errors.family_full')])
        ->and(Person::query()->where('display_name', 'One too many')->count())->toBe(0);
});

it('is open to a managing adult, and closed to an adult without that right, a stranger and a former member', function (string $who, bool $allowed): void {
    [, , $group] = depFamily();
    [$user, $person] = PeopleFixtures::patient('Salma');
    match ($who) {
        'manager' => PeopleFixtures::adult($group, $person),
        'adult' => PeopleFixtures::adult($group, $person, manages: false),
        'former' => PeopleFixtures::adult($group, $person)->forceFill(['left_at' => CarbonImmutable::now()])->save(),
        default => null,
    };
    PeopleFixtures::sync($person);
    // A right somewhere else gives nothing here.
    PeopleFixtures::dependant(PeopleFixtures::group($person), 'Own child');
    PeopleFixtures::web($user);

    PeopleFixtures::visit("/app/family/{$group->id}/dependants/new")->assertStatus($allowed ? 200 : 404);
    $answer = PeopleFixtures::form('post', "/app/family/{$group->id}/dependants", depForm(['name' => 'New one']))->assertStatus(303);
    expect(array_keys(PeopleFixtures::errors($answer)))->toBe($allowed ? [] : ['form']);
    expect(Person::query()->where('display_name', 'New one')->count())->toBe($allowed ? 1 : 0);
})->with([['manager', true], ['adult', false], ['stranger', false], ['former', false]]);

it('removes a dependant: the record kept, the access gone, the other manager told, the role synced', function (): void {
    [$user, , $group, $child] = depFamily();
    [$other, $adult] = PeopleFixtures::patient('Salma');
    PeopleFixtures::adult($group, $adult);
    PeopleFixtures::web($user, stepUp: true);

    PeopleFixtures::form('delete', "/app/family/{$group->id}/dependants/{$child->id}", ['reason' => 'no_longer_managed'], '/app/family')
        ->assertStatus(303)->assertSessionHasNoErrors();

    $row = FamilyMember::query()->where('person_id', $child->id)->sole();
    expect($child->refresh()->deleted_at)->not->toBeNull()
        ->and($row->left_at?->equalTo(CarbonImmutable::parse($child->deleted_at)))->toBeTrue()
        ->and($child->display_name)->toBe('Tuni')
        ->and(depNotices($other, 'accounts.dependant_removed'))->toBe(1)
        ->and(depNotices($user, 'accounts.dependant_removed'))->toBe(0)
        ->and(DB::table('notifications')->where('template_key', 'accounts.dependant_removed')->value('person_id'))->toBe($child->id);
    ActingFor::assertAuditedActingFor($child->id, 'dependant.removed');
    PeopleFixtures::visit("/app/people/{$child->id}")->assertNotFound();
});

it('takes the family role back from a holder who removed the last dependant', function (): void {
    [$user, , $group, $child] = depFamily();
    expect(depHasRole($user, 'FAD'))->toBeTrue();
    PeopleFixtures::web($user, stepUp: true);

    PeopleFixtures::form('delete', "/app/family/{$group->id}/dependants/{$child->id}");

    expect(depHasRole($user, 'FAD'))->toBeFalse();
});

it('needs a fresh step-up and no cool-off to remove a dependant', function (): void {
    [$user, , $group, $child] = depFamily();
    $url = "/app/family/{$group->id}/dependants/{$child->id}";
    PeopleFixtures::web($user);
    PeopleFixtures::form('delete', $url)->assertSessionHas(AuthProblem::FLASH.'.code', 'step_up_required');

    $user->forceFill(['pin_reset_at' => CarbonImmutable::now()->subHour()])->save();
    PeopleFixtures::web($user, stepUp: true);
    PeopleFixtures::form('delete', $url)->assertSessionHas(AuthProblem::FLASH.'.code', 'cooloff_active');

    expect($child->refresh()->deleted_at)->toBeNull();
});

it('keeps a dependant who has something live, a booking say', function (): void {
    [$user, , $group, $child] = depFamily();
    app()->bind('dep.live', fn () => new class implements PersonRemovalCheck
    {
        public function liveItems(string $personId): array
        {
            return ['booking'];
        }
    });
    app()->tag(['dep.live'], PersonDataRegistry::REMOVAL_CHECKS);
    PeopleFixtures::web($user, stepUp: true);

    $answer = PeopleFixtures::form('delete', "/app/family/{$group->id}/dependants/{$child->id}");

    expect(PeopleFixtures::errors($answer))->toBe(['form' => __('accounts_errors.dependant_has_live_items')])
        ->and($child->refresh()->deleted_at)->toBeNull();
});

it('removes only through the group the dependant is in, and only by a manager of it', function (string $who): void {
    [$user, $holder, $group, $child] = depFamily();
    [$other, $person] = PeopleFixtures::patient('Salma');
    $foreign = PeopleFixtures::group($person);
    PeopleFixtures::dependant($foreign, 'Their child');
    if ($who === 'adult without the right') {
        PeopleFixtures::adult($group, $person, manages: false);
    }
    [$actor, $url] = match ($who) {
        'the wrong group of a manager' => [$other, "/app/family/{$foreign->id}/dependants/{$child->id}"],
        'the holder as a dependant' => [$user, "/app/family/{$group->id}/dependants/{$holder->id}"],
        default => [$other, "/app/family/{$group->id}/dependants/{$child->id}"],
    };
    PeopleFixtures::web($actor, stepUp: true);

    PeopleFixtures::form('delete', $url)->assertStatus(303)->assertSessionHasErrors('form');
    expect($child->refresh()->deleted_at)->toBeNull()->and($holder->refresh()->deleted_at)->toBeNull();
})->with(['a stranger', 'adult without the right', 'the wrong group of a manager', 'the holder as a dependant']);

it('adds and removes from the app: POST /profiles and DELETE /profiles/{id}', function (): void {
    [$user] = PeopleFixtures::patient('Karim Ali');
    $body = depForm(['birth_date' => '2020-05-01']);

    $made = PeopleFixtures::api('POST', '/api/v1/profiles', $body, PeopleFixtures::app($user))->assertCreated()->json();
    $group = FamilyGroup::query()->sole();
    expect($made['name'])->toBe('Tuni')->and($made['family_id'])->toBe($group->id);

    PeopleFixtures::api('POST', '/api/v1/profiles', ['family_id' => $group->id, ...depForm(['name' => 'Rafi', 'birth_date' => '2021-05-01'])], PeopleFixtures::app($user))->assertCreated();
    PeopleFixtures::api('POST', '/api/v1/profiles', $body, PeopleFixtures::app($user))->assertConflict()->assertJsonPath('code', 'already_holds_family');

    PeopleFixtures::api('DELETE', "/api/v1/profiles/{$made['id']}", [], PeopleFixtures::app($user))->assertForbidden()->assertJsonPath('code', 'step_up_required');
    PeopleFixtures::api('DELETE', "/api/v1/profiles/{$made['id']}", [], PeopleFixtures::app($user, stepUp: true))->assertNoContent();
    expect(Person::query()->findOrFail($made['id'])->deleted_at)->not->toBeNull();
});

it('asks for the declaration from accounts.own_account_age on, whatever the setting', function (int $age, string $birth, bool $needed): void {
    app(SettingsService::class)->asSystem()->set('accounts.own_account_age', $age, SettingScope::global(), 'Test');
    [$user, $holder] = PeopleFixtures::patient();
    $group = PeopleFixtures::group($holder);
    PeopleFixtures::web($user);

    [, $props] = PeopleFixtures::page("/app/family/{$group->id}/dependants/new");
    $answer = PeopleFixtures::form('post', "/app/family/{$group->id}/dependants", depForm(['birth_date' => $birth]));

    expect($props['ownAccountAge'])->toBe($age)
        ->and(array_keys(PeopleFixtures::errors($answer)))->toBe($needed ? ['declaration'] : [])
        ->and(Person::query()->whereNull('user_id')->count())->toBe($needed ? 0 : 1);
})->with([
    '18: the birthday itself' => [18, '15/01/2009', true],
    '18: one day younger' => [18, '16/01/2009', false],
    '16: the birthday itself' => [16, '15/01/2011', true],
    '16: one day younger' => [16, '16/01/2011', false],
]);
