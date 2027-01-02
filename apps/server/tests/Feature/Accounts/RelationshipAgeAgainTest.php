<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * A relation is asked against the ages of the two when a dependant is added (DependantTest). Here: it is asked again whenever a birth date
 * of one of the two is corrected, by the family and by operations, in the transaction that saves the date.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** @return array{0: User, 1: Person, 2: Person} the login of a holder born 1990-04-12, their person, and a dependant */
function ageFamily(string $born, string $relationship): array
{
    [$user, $holder] = PeopleFixtures::patient('Karim Ali', '1990-04-12');

    return [$user, $holder, PeopleFixtures::dependant(PeopleFixtures::group($holder), 'Tuni', $born, $relationship)];
}

/** What a correction by operations sends. */
function ageByOffice(Person $person, User $asker, string $born, ?User $office = null): TestResponse
{
    $request = DataRightsRequest::factory()->create(['person_id' => $person->id, 'requested_by' => $asker->id, 'type' => 'correction', 'details_enc' => 'It is wrong']);
    $request->forceFill(['status' => 'in_progress'])->save();
    RightsFixtures::panel($office ?? AccessFixtures::staff(['OPS'], 'Ops One'));

    return test()->patchJson("/admin/data-requests/{$request->id}", [
        'status' => 'done', 'note' => '', 'outcome' => 'We corrected it', 'name' => $person->display_name, 'birth_date' => $born, 'sex' => $person->sex,
        'preferred_language' => $person->preferred_language, 'blood_group' => $person->blood_group, 'version' => PeopleFixtures::version($person),
    ]);
}

/** A new dependant, as the form sends them. @return array<string, mixed> */
function ageNew(string $born, string $relationship, Person $seenBy): array
{
    return [
        'name' => 'Rahima Ali', 'birth_date' => implode('/', array_reverse(explode('-', $born))), 'sex' => 'female', 'upazila_id' => AccountsFlowsFixtures::upazila(),
        'preferred_language' => 'bn', 'blood_group' => null, 'relationship' => $relationship, 'ticks' => ['signup_required' => true, 'signup_optional' => false],
        'versions' => ['signup_required' => 1, 'signup_optional' => 1, 'dependant_permission' => 2], 'declaration' => true,
        'seen_by' => FamilyMember::query()->where('person_id', $seenBy->id)->pluck('id')->all(),
    ];
}

/**
 * The form of the family, with the yes of an adult dependant, so that only the relation can stand in the way.
 *
 * @param  list<Person>  $seenBy  the other adults whose names stood beside the yes
 */
function ageByFamily(Person $person, User $user, string $born, array $seenBy = []): TestResponse
{
    PeopleFixtures::web($user);

    return PeopleFixtures::form('put', "/app/people/{$person->id}/profile", [
        'birth_date' => implode('/', array_reverse(explode('-', $born))), 'version' => PeopleFixtures::version($person),
        'declaration' => true, 'versions' => ['dependant_permission' => 2],
        'seen_by' => FamilyMember::query()->whereIn('person_id', array_column($seenBy, 'id'))->pluck('id')->all(),
    ], "/app/people/{$person->id}");
}

it('asks the relation again when the birth date of a dependant is corrected by the family', function (string $was, string $relationship, string $born, bool $fits): void {
    [$user, , $dependant] = ageFamily($was, $relationship);
    $yes = DB::table('consent_records')->count();

    $answer = ageByFamily($dependant, $user, $born);

    $fits ? $answer->assertSessionHasNoErrors() : $answer->assertSessionHasErrors(['birth_date' => __('accounts_errors.relationship_age')]);
    expect($dependant->refresh()->birth_date?->format('Y-m-d'))->toBe($fits ? $born : $was)
        ->and($fits || DB::table('consent_records')->count() === $yes)->toBeTrue()
        ->and(AccessFixtures::audits('person.updated'))->toHaveCount($fits ? 1 : 0);
})->with([
    'a daughter older than the holder' => ['2020-05-01', 'daughter', '1960-02-01', false],
    'a daughter of the same day' => ['2020-05-01', 'daughter', '1990-04-12', false],
    'a daughter who is younger' => ['2020-05-01', 'daughter', '2012-02-01', true],
    'a mother younger than the holder' => ['1960-05-01', 'mother', '1996-05-01', false],
    'a mother who is older' => ['1960-05-01', 'mother', '1966-05-01', true],
    'a wife who is a child' => ['1995-05-01', 'spouse', '2019-05-01', false],
    'a sister of any age' => ['2020-05-01', 'sibling', '1985-05-01', true],
]);

it('asks it again when the holder corrects the own birth date', function (string $born, string $relationship, string $own, bool $fits): void {
    [$user, $holder] = ageFamily($born, $relationship);

    $answer = ageByFamily($holder, $user, $own);

    $fits ? $answer->assertSessionHasNoErrors() : $answer->assertSessionHasErrors(['birth_date' => __('accounts_errors.relationship_age')]);
    expect($holder->refresh()->birth_date?->format('Y-m-d'))->toBe($fits ? $own : '1990-04-12');
})->with([
    'younger than the son' => ['2000-05-01', 'son', '2002-01-01', false], 'older than the son' => ['2000-05-01', 'son', '1975-01-01', true],
    'older than the father' => ['1960-05-01', 'father', '1955-01-01', false], 'younger than the father' => ['1960-05-01', 'father', '1994-01-01', true],
]);

it('asks it of operations too, for both of the two, and moves nothing of the request', function (string $who, string $born): void {
    [$user, $holder, $daughter] = ageFamily('2005-05-01', 'daughter');
    $person = $who === 'holder' ? $holder : $daughter;
    $was = $person->birth_date?->format('Y-m-d');

    ageByOffice($person, $user, $born)->assertStatus(422)->assertJsonPath('code', 'relationship_age')->assertJsonStructure(['errors' => ['birth_date']]);

    expect($person->refresh()->birth_date?->format('Y-m-d'))->toBe($was)
        ->and(DataRightsRequest::query()->sole()->status)->toBe('in_progress');
})->with([['dependant', '1960-01-01'], ['holder', '2006-01-01']]);

it('answers the app with the same code on the field of the date', function (): void {
    [$user, , $daughter] = ageFamily('2020-05-01', 'daughter');

    PeopleFixtures::api('PATCH', "/api/v1/profiles/{$daughter->id}", ['birth_date' => '1989-01-01'],
        ['If-Match' => PeopleFixtures::version($daughter), ...PeopleFixtures::app($user)])
        ->assertStatus(422)->assertJsonPath('code', 'relationship_age')->assertJsonStructure(['errors' => ['birth_date']]);
});

it('holds nobody up for a relation that did not fit before, nor for somebody who has left the family', function (string $case): void {
    [$user, $holder, $mother] = ageFamily($case === 'never fitted' ? '2015-05-01' : '1960-05-01', 'mother');
    if ($case === 'left') {
        FamilyMember::query()->where('person_id', $mother->id)->update(['left_at' => now()]);
    }

    $case === 'left'
        ? ageByFamily($holder, $user, '1950-01-01')->assertSessionHasNoErrors()
        : ageByFamily($mother, $user, '2014-05-01')->assertSessionHasNoErrors();

    expect(($case === 'left' ? $holder : $mother)->refresh()->birth_date?->format('Y-m-d'))->toBe($case === 'left' ? '1950-01-01' : '2014-05-01');
})->with(['never fitted', 'left']);

it('tells another adult of the family no more than the year: every day of the birth year of the holder gets the same answer', function (string $relationship, string $firstNo): void {
    [, $holder, $dependant] = ageFamily($relationship === 'mother' ? '1960-05-01' : '2000-05-01', $relationship);
    $group = FamilyGroup::query()->sole();
    [$wife, $own] = PeopleFixtures::patient('Salma Begum', '1992-04-12');
    PeopleFixtures::adult($group, $own);

    foreach (['1990-01-01', '1990-04-11', '1990-04-13', '1990-12-31'] as $born) {
        ageByFamily($dependant->refresh(), $wife, $born, seenBy: [$holder])->assertSessionHasNoErrors();
        PeopleFixtures::form('post', "/app/family/{$group->id}/dependants", ageNew($born, $relationship, $holder))->assertSessionHasNoErrors();
    }
    ageByFamily($dependant->refresh(), $wife, $firstNo, seenBy: [$holder])->assertSessionHasErrors(['birth_date' => __('accounts_errors.relationship_age')]);
    PeopleFixtures::form('post', "/app/family/{$group->id}/dependants", ageNew($firstNo, $relationship, $holder))->assertSessionHasErrors(['relationship' => __('accounts_errors.relationship_age')]);
})->with([['daughter', '1989-12-31'], ['mother', '1991-01-01']]);

/** The code a save was refused with on the field of the date, or null. */
function ageProblem(TestResponse $answer): ?string
{
    $said = PeopleFixtures::errors($answer)['birth_date'] ?? PeopleFixtures::errors($answer)['relationship'] ?? null;

    return match ($said) {
        null => null,
        __('accounts_errors.relationship_age') => 'relationship_age',
        default => str_starts_with($said, (string) strstr((string) __('accounts_errors.birth_date_limit'), '{h}', true)) ? 'birth_date_limit' : $said,
    };
}

it('takes five birth dates of one person from one login a day, refused ones too, and then none', function (): void {
    [$user, , $daughter] = ageFamily('2020-05-01', 'daughter');
    $tried = [];
    foreach (['1960-01-01', '1970-01-01', '2012-01-01', '1980-01-01', '2013-01-01'] as $born) {
        $tried[] = ageProblem(ageByFamily($daughter->refresh(), $user, $born));
    }
    expect($tried)->toBe(['relationship_age', 'relationship_age', null, 'relationship_age', null]);

    // A date that was tried before is no new one, and a save without a new date is none at all.
    expect(ageProblem(ageByFamily($daughter->refresh(), $user, '2012-01-01')))->toBeNull()
        ->and(ageProblem(ageByFamily($daughter->refresh(), $user, '2012-01-01')))->toBeNull();

    expect(ageProblem(ageByFamily($daughter->refresh(), $user, '2014-01-01')))->toBe('birth_date_limit')
        ->and(ageProblem(ageByFamily($daughter->refresh(), $user, '1961-01-01')))->toBe('birth_date_limit')
        ->and($daughter->refresh()->birth_date?->format('Y-m-d'))->toBe('2012-01-01');
    PeopleFixtures::api('PATCH', "/api/v1/profiles/{$daughter->id}", ['birth_date' => '2015-01-01'], ['If-Match' => PeopleFixtures::version($daughter), ...PeopleFixtures::app($user)])
        ->assertStatus(429)->assertJsonPath('code', 'birth_date_limit');
    // The name can still be saved, and another person has a count of their own.
    PeopleFixtures::web($user);
    PeopleFixtures::form('put', "/app/people/{$daughter->id}/profile", ['name' => 'Tuni Akter', 'birth_date' => '01/01/2012', 'version' => PeopleFixtures::version($daughter)])->assertSessionHasNoErrors();
    $son = PeopleFixtures::dependant(FamilyGroup::query()->sole(), 'Rafi', '2018-05-01', 'son');
    expect(ageProblem(ageByFamily($son, $user, '2017-01-01')))->toBeNull();

    $this->travel(1441)->minutes();
    $this->clock->advance('1441 minutes');
    expect(ageProblem(ageByFamily($daughter->refresh(), $user, '2014-01-01')))->toBeNull();
});

it('counts the refused dates of new dependants for an adult who is not the holder, and takes the number from the setting', function (): void {
    app(SettingsService::class)->asSystem()->set('rate_limits.birth_date_tries', [2, 1440], SettingScope::global(), 'Test');
    [$user, $holder] = ageFamily('2020-05-01', 'daughter');
    $group = FamilyGroup::query()->sole();
    [$wife, $own] = PeopleFixtures::patient('Salma Begum', '1992-04-12');
    PeopleFixtures::adult($group, $own);
    PeopleFixtures::web($wife);
    $add = fn (string $born, Person $seenBy): ?string => ageProblem(PeopleFixtures::form('post', "/app/family/{$group->id}/dependants", ageNew($born, 'daughter', $seenBy)));

    // Dates that fit are the work of a family and not counted.
    expect([$add('2012-01-01', $holder), $add('2013-01-01', $holder), $add('2014-01-01', $holder)])->toBe([null, null, null])
        ->and([$add('1960-01-01', $holder), $add('1970-01-01', $holder)])->toBe(['relationship_age', 'relationship_age'])
        ->and([$add('1980-01-01', $holder), $add('2015-01-01', $holder)])->toBe(['birth_date_limit', 'birth_date_limit']);

    // The holder learns nothing about themselves, so nothing is counted for them.
    PeopleFixtures::web($user);
    expect([$add('1960-01-01', $own), $add('1970-01-01', $own), $add('1980-01-01', $own), $add('2015-01-01', $own)])
        ->toBe(['relationship_age', 'relationship_age', 'relationship_age', null]);
});

it('counts the corrections of operations for the one who makes them', function (): void {
    app(SettingsService::class)->asSystem()->set('rate_limits.birth_date_tries', [1, 1440], SettingScope::global(), 'Test');
    [$user, , $daughter] = ageFamily('2005-05-01', 'daughter');
    $office = AccessFixtures::staff(['OPS'], 'Ops One');

    ageByOffice($daughter, $user, '1960-01-01', $office)->assertStatus(422)->assertJsonPath('code', 'relationship_age');
    ageByOffice($daughter, $user, '1970-01-01', $office)->assertStatus(429)->assertJsonPath('code', 'birth_date_limit');
    ageByOffice($daughter, $user, '1970-01-01', AccessFixtures::staff(['OPS'], 'Ops Two'))->assertStatus(422)->assertJsonPath('code', 'relationship_age');
});

it('tells operations no more than the year either', function (): void {
    [$user, $holder] = ageFamily('2000-05-01', 'daughter');

    ageByOffice($holder, $user, '2000-12-31')->assertStatus(303);
    ageByOffice($holder->refresh(), $user, '2001-01-01')->assertStatus(422)->assertJsonPath('code', 'relationship_age');
});

it('does not measure a dependant against somebody who took the family over: the relation was said of the holder before', function (): void {
    [, $founder, $son] = ageFamily('2000-05-01', 'son');
    $group = FamilyGroup::query()->sole();
    [$wife, $next] = PeopleFixtures::patient('Rahima Begum', '1999-04-12');
    $row = PeopleFixtures::adult($group, $next);
    $row->forceFill(['relationship' => 'spouse'])->save();
    FamilyMember::query()->where('person_id', $founder->id)->update(['member_role' => 'adult']);
    $row->forceFill(['member_role' => 'holder'])->save();
    DB::table('family_groups')->where('id', $group->id)->update(['holder_member_id' => $row->id]);

    ageByFamily($son, $wife, '1998-05-01', seenBy: [$founder])->assertSessionHasNoErrors();

    expect($son->refresh()->birth_date?->format('Y-m-d'))->toBe('1998-05-01');
});

it('asks nothing of a dependant whose relation was never written down', function (): void {
    [$user, , $person] = ageFamily('2000-05-01', 'son');
    FamilyMember::query()->where('person_id', $person->id)->update(['relationship' => null]);

    ageByFamily($person, $user, '1960-05-01')->assertSessionHasNoErrors();

    expect($person->refresh()->birth_date?->format('Y-m-d'))->toBe('1960-05-01');
});

it('takes the lock of the family before the one of the person, so two corrections of one family wait for each other', function (string $door): void {
    [$user, $holder] = ageFamily('2000-05-01', 'son');
    $locks = [];
    DB::listen(function ($query) use (&$locks): void {
        if (preg_match('/^update "?(?:\w+"?\.)?"?(family_groups|persons)"? set updated_at = updated_at/i', $query->sql, $found) === 1) {
            $locks[] = $found[1];
        }
    });

    $door === 'family' ? ageByFamily($holder, $user, '1985-01-01')->assertSessionHasNoErrors() : ageByOffice($holder, $user, '1985-01-01')->assertStatus(303);

    expect($locks[0] ?? null)->toBe('family_groups')->and($locks)->toContain('persons');
})->with(['family', 'office']);
