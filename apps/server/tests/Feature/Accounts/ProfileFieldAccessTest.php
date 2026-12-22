<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PersonAllergy;
use App\Modules\Accounts\Models\PersonCondition;
use App\Modules\Accounts\Models\PersonIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\ActingFor;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 48: who reads and who edits which profile field, asked through the routes: the keys that are there
 * AND the keys that are absent, for every reader, on the page and on its API twin; what each may save; and the access
 * log row of every read of another person's health fields (decision 19).
 */

const PFA_DISPLAY = ['personId', 'name', 'age', 'sex'];
const PFA_LOCALE_AREA = ['preferredLanguage', 'upazilaId'];
const PFA_HEALTH = ['bloodGroup', 'allergies', 'conditions'];
const PFA_PRIVATE = ['birthDate', 'nidMasked', 'address', 'completenessPct', 'missingFields'];

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** A patient with every profile field filled. @return array{0: User, 1: Person} */
function pfaOwner(): array
{
    [$user, $person] = PeopleFixtures::patient('Salma Ali', '1950-03-04');
    $person->forceFill(['upazila_id' => AccountsFlowsFixtures::upazila(), 'blood_group' => 'O+'])->save();
    pfaHealth($person, $user);

    return [$user, $person->refresh()];
}

function pfaHealth(Person $person, User $recorder): void
{
    PersonAllergy::factory()->create(['person_id' => $person->id, 'recorded_by' => $recorder->id]);
    PersonCondition::factory()->create(['person_id' => $person->id, 'recorded_by' => $recorder->id]);
    PersonIdentity::factory()->create(['person_id' => $person->id, 'address_enc' => 'House 7, Barguna']);
}

/** An adult of a common family who holds family shares of these scopes on $owner. @param list<string> $scopes */
function pfaSharer(User $owner, Person $person, array $scopes): User
{
    [$viewer, $viewerPerson] = PeopleFixtures::patient('Karim Ali');
    PeopleFixtures::adult(PeopleFixtures::group($viewerPerson), $person);
    foreach ($scopes as $scope) {
        AccessGrant::factory()->create([
            'person_id' => $person->id, 'grantee_type' => 'user', 'grantee_id' => $viewer->id, 'scope' => $scope,
            'valid_from' => CarbonImmutable::now()->subHour(), 'granted_by' => $owner->id,
        ]);
    }

    return $viewer;
}

/** @return list<object> */
function pfaReads(User $reader): array
{
    return DB::table('access_logs')->where('user_id', $reader->id)->get()->all();
}

/** The page keys turned into the API's. @param list<string> $keys @return list<string> */
function pfaApi(array $keys): array
{
    return array_map(fn (string $key): string => $key === 'personId' ? 'id' : Str::snake($key), $keys);
}

it('shows each reader exactly their field groups, on the page and on the API', function (string $reader, array $scopes, array $keys, ?string $basis): void {
    [$owner, $person] = pfaOwner();
    $viewer = $reader === 'caregiver' ? ActingFor::asCaregiver($person, $scopes) : pfaSharer($owner, $person, $scopes);
    PeopleFixtures::web($viewer);

    [$component, $props] = PeopleFixtures::page("/app/people/{$person->id}");

    expect($component)->toBe('patient/account/family-member')
        ->and(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and(array_keys($props['person']))->toEqualCanonicalizing($keys)
        ->and(pfaReads($viewer))->toHaveCount($basis === null ? 0 : 1);

    $api = PeopleFixtures::api('GET', "/api/v1/profiles/{$person->id}", headers: PeopleFixtures::app($viewer))->assertOk();
    expect(array_keys($api->json()))->toEqualCanonicalizing(pfaApi($keys));

    if ($basis !== null) {
        $reads = pfaReads($viewer);
        expect($reads)->toHaveCount(2)
            ->and(array_unique(array_column($reads, 'basis')))->toBe([$basis])
            ->and(array_unique(array_column($reads, 'person_id')))->toBe([$person->id]);
    }
})->with([
    'caregiver, profile only' => ['caregiver', [], PFA_DISPLAY, null],
    'caregiver, bookings' => ['caregiver', ['bookings'], PFA_DISPLAY, null],
    'caregiver, vault and payments' => ['caregiver', ['vault_all', 'payments'], PFA_DISPLAY, null],
    'caregiver, act_for' => ['caregiver', ['act_for'], [...PFA_DISPLAY, ...PFA_LOCALE_AREA], null],
    'caregiver, prescriptions' => ['caregiver', ['prescriptions'], [...PFA_DISPLAY, ...PFA_HEALTH], 'acting_for'],
    'caregiver, consults' => ['caregiver', ['consults'], [...PFA_DISPLAY, ...PFA_HEALTH], 'acting_for'],
    'share, profile only' => ['share', ['profile'], PFA_DISPLAY, null],
    'share, bookings' => ['share', ['profile', 'bookings'], PFA_DISPLAY, null],
    'share, prescriptions' => ['share', ['profile', 'prescriptions'], [...PFA_DISPLAY, ...PFA_HEALTH], 'share'],
    'share, consults' => ['share', ['profile', 'consults'], [...PFA_DISPLAY, ...PFA_HEALTH], 'share'],
]);

it('shows a family manager every field of a dependant, and logs the read', function (): void {
    [$user, $holder] = PeopleFixtures::patient('Karim Ali');
    $child = PeopleFixtures::dependant(PeopleFixtures::group($holder));
    pfaHealth($child, $user);
    PeopleFixtures::web($user);

    [, $props] = PeopleFixtures::page("/app/people/{$child->id}");

    expect(array_keys($props['person']))->toEqualCanonicalizing([...PFA_DISPLAY, ...PFA_LOCALE_AREA, ...PFA_HEALTH, ...PFA_PRIVATE])
        ->and($props['person']['address'])->toBe('House 7, Barguna')
        ->and($props['person']['nidMasked'])->toMatch('/\A\*+\d{4}\z/')
        ->and(array_column(pfaReads($user), 'basis'))->toBe(['acting_for'])
        ->and($props['editable'])->toBe(['display_name', 'birth_date', 'sex', 'preferred_language', 'upazila_id', 'blood_group', 'allergies', 'conditions', 'nid', 'address']);
});

it('writes no access log row when a person reads their own profile', function (): void {
    [$owner, $person] = pfaOwner();
    PeopleFixtures::web($owner);

    [, $props] = PeopleFixtures::page('/app/account');

    expect($props['person']['allergies'])->toHaveCount(1)
        ->and($props['person']['conditions'])->toHaveCount(1)
        ->and(pfaReads($owner))->toBe([])
        ->and((string) json_encode($props))->not->toContain((string) PersonIdentity::query()->where('person_id', $person->id)->value('nid_number_enc'));
});

it('gives a reader who may edit nothing no version, no form and no link to one', function (): void {
    [, $person] = pfaOwner();
    PeopleFixtures::web(ActingFor::asCaregiver($person, ['prescriptions']));

    [, $props] = PeopleFixtures::page("/app/people/{$person->id}");

    expect($props['editable'])->toBe([])
        ->and($props['version'])->toBeNull()
        ->and($props['areas'])->toBeNull()
        ->and($props['membership'])->toBeNull()
        ->and(array_filter($props['actions']))->toBe(['back' => '/app/caregivers'])
        ->and($props['person']['allergies'][0]['updateUrl'])->toBeNull()
        ->and($props['person']['conditions'][0]['removeUrl'])->toBeNull();
});

it('lets a caregiver with act_for save the language and the upazila, and nothing else', function (): void {
    [, $person] = pfaOwner();
    $caregiver = ActingFor::asCaregiver($person, ['act_for']);
    PeopleFixtures::web($caregiver);
    $other = (string) DB::table('areas')->where('level', 'upazila')->where('id', '<>', $person->upazila_id)->value('id');
    $url = "/app/people/{$person->id}/profile";

    [, $props] = PeopleFixtures::page("/app/people/{$person->id}");
    expect($props['editable'])->toBe(['preferred_language', 'upazila_id'])->and($props['areas'])->not->toBeNull();

    PeopleFixtures::form('put', $url, ['preferred_language' => 'en', 'upazila_id' => $other, 'version' => $props['version']])->assertStatus(303);
    expect($person->fresh()->preferred_language)->toBe('en')->and($person->fresh()->upazila_id)->toBe($other);
    ActingFor::assertAuditedActingFor($person->id, 'person.updated');

    // One field too many refuses the whole save, the two allowed ones with it.
    $refused = PeopleFixtures::form('put', $url, ['preferred_language' => 'bn', 'name' => 'Someone Else', 'version' => PeopleFixtures::version($person)]);
    expect(PeopleFixtures::errors($refused))->toBe(['form' => __('accounts_errors.field_not_allowed')])
        ->and($person->fresh()->preferred_language)->toBe('en')
        ->and($person->fresh()->display_name)->toBe('Salma Ali');
});

it('refuses each field a caregiver with act_for may not edit, on the API', function (string $field, string $value): void {
    [, $person] = pfaOwner();
    $caregiver = ActingFor::asCaregiver($person, ['act_for']);

    PeopleFixtures::api('PATCH', "/api/v1/profiles/{$person->id}", [$field => $value],
        ['If-Match' => PeopleFixtures::version($person), ...PeopleFixtures::app($caregiver)])
        ->assertStatus(422)->assertJsonPath('code', 'field_not_allowed');
})->with([['name', 'Someone'], ['birth_date', '1951-01-01'], ['sex', 'male'], ['blood_group', 'A+']]);

it('answers 404 to a save by a reader who may edit nothing', function (string $reader): void {
    [$owner, $person] = pfaOwner();
    $viewer = $reader === 'caregiver' ? ActingFor::asCaregiver($person, ['bookings', 'prescriptions']) : pfaSharer($owner, $person, ['profile', 'consults']);
    PeopleFixtures::web($viewer);

    PeopleFixtures::form('put', "/app/people/{$person->id}/profile", ['preferred_language' => 'en', 'version' => PeopleFixtures::version($person)])->assertNotFound();
    expect($person->fresh()->preferred_language)->toBe('bn');
})->with(['caregiver', 'share']);

it('takes the fields away on the next request after a revoke', function (): void {
    [, $person] = pfaOwner();
    $caregiver = ActingFor::asCaregiver($person, ['prescriptions']);
    $headers = PeopleFixtures::app($caregiver);
    expect(PeopleFixtures::api('GET', "/api/v1/profiles/{$person->id}", headers: $headers)->json())->toHaveKey('allergies');

    DB::table('access_grants')->where('person_id', $person->id)->where('scope', 'prescriptions')->update(['revoked_at' => CarbonImmutable::now()]);

    expect(PeopleFixtures::api('GET', "/api/v1/profiles/{$person->id}", headers: $headers)->json())->not->toHaveKey('allergies');
});
