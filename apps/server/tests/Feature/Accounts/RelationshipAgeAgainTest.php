<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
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
function ageByOffice(Person $person, User $asker, string $born): TestResponse
{
    $request = DataRightsRequest::factory()->create(['person_id' => $person->id, 'requested_by' => $asker->id, 'type' => 'correction', 'details_enc' => 'It is wrong']);
    $request->forceFill(['status' => 'in_progress'])->save();
    RightsFixtures::panel(AccessFixtures::staff(['OPS'], 'Ops One'));

    return test()->patchJson("/admin/data-requests/{$request->id}", [
        'status' => 'done', 'note' => '', 'outcome' => 'We corrected it', 'name' => $person->display_name, 'birth_date' => $born, 'sex' => $person->sex,
        'preferred_language' => $person->preferred_language, 'blood_group' => $person->blood_group, 'version' => PeopleFixtures::version($person),
    ]);
}

/** The form of the family, with the yes of an adult dependant, so that only the relation can stand in the way. */
function ageByFamily(Person $person, User $user, string $born): TestResponse
{
    PeopleFixtures::web($user);

    return PeopleFixtures::form('put', "/app/people/{$person->id}/profile", [
        'birth_date' => implode('/', array_reverse(explode('-', $born))), 'version' => PeopleFixtures::version($person),
        'declaration' => true, 'versions' => ['dependant_permission' => 2],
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
