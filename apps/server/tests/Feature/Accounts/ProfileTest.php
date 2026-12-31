<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Ui\Words;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\ActingFor;
use Tests\Support\PeopleFixtures;
use Tests\Support\TextFixtures;

/*
 * plan-WP-08 decisions 5, 6, 8 and 48: the own profile and a managed person's profile go through one Action
 * (UpdateProfile), with the row version of the person, the completeness of the required fields and an audit row that
 * names who was acted for. Who reads which field is ProfileFieldAccessTest's.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** The whole profile form of $person with some fields changed. @param array<string, mixed> $change @return array<string, mixed> */
function prfForm(Person $person, array $change = []): array
{
    return array_replace([
        'name' => $person->display_name,
        'birth_date' => CarbonImmutable::parse((string) $person->birth_date)->format('d/m/Y'),
        'sex' => $person->sex,
        'upazila_id' => $person->upazila_id ?? AccountsFlowsFixtures::upazila(),
        'preferred_language' => $person->preferred_language,
        'blood_group' => $person->blood_group,
        'version' => PeopleFixtures::version($person),
    ], $change);
}

/** @param list<string> $fields */
function prfRequired(array $fields): void
{
    app(SettingsService::class)->asSystem()->set('accounts.profile_required_fields', $fields, SettingScope::global(), 'Test');
}

it('opens the own profile page with exactly the props of the contract', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);

    [$component, $props] = PeopleFixtures::page('/app/account');

    expect($component)->toBe('patient/account/profile')
        ->and(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['person']['personId'])->toBe($person->id)
        ->and($props['person']['name'])->toBe('Rahima Begum')
        ->and($props['person']['birthDate'])->toBe('1990-04-12')
        ->and($props['person']['age'])->toBe(36)
        ->and($props['person']['nidMasked'])->toBeNull()
        ->and($props['person']['missingFields'])->toBe(['area'])
        ->and($props['version'])->toBe(PeopleFixtures::version($person))
        ->and($props['ownAccountAge'])->toBe(app(SettingsService::class)->int('accounts.own_account_age'))
        ->and($props['actions']['saveProfile'])->toBe("/app/people/{$person->id}/profile")
        ->and($props['actions']['showNid'])->toBeNull()
        ->and(array_column($props['tabs'], 'key'))->toBe([
            'profile', 'family', 'caregivers', 'sharing', 'access_log', 'consents', 'data_rights', 'preferences', 'security',
        ]);
});

it('sends a guest to sign in, on every page of the area', function (): void {
    $this->get('/app/account')->assertRedirect();
    $this->getJson('/api/v1/me')->assertUnauthorized();
});

it('saves every field of the own profile, recomputes the completeness and writes one audit row', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);
    $upazila = AccountsFlowsFixtures::upazila();

    PeopleFixtures::form('put', "/app/people/{$person->id}/profile", prfForm($person, [
        'name' => "  Rahima  O'Neil-Begum ", 'birth_date' => '01/02/1988', 'sex' => 'other', 'upazila_id' => $upazila,
        'preferred_language' => 'en', 'blood_group' => 'AB-',
    ]))->assertStatus(303)->assertSessionHasNoErrors();

    $fresh = $person->fresh();
    expect($fresh->display_name)->toBe("Rahima O'Neil-Begum")
        ->and(CarbonImmutable::parse((string) $fresh->birth_date)->format('Y-m-d'))->toBe('1988-02-01')
        ->and($fresh->sex)->toBe('other')
        ->and($fresh->upazila_id)->toBe($upazila)
        ->and($fresh->preferred_language)->toBe('en')
        ->and($fresh->blood_group)->toBe('AB-')
        ->and($fresh->completeness_pct)->toBe(100);

    $audits = AccessFixtures::audits('person.updated');
    expect($audits)->toHaveCount(1)
        ->and($audits[0]->subject_id)->toBe($person->id)
        ->and($audits[0]->actor_user_id)->toBe($user->id)
        ->and($audits[0]->acting_for_person_id)->toBeNull()
        // A name or a birth date never reaches the trail as text.
        ->and(TextFixtures::withoutIds((string) $audits[0]->after))->not->toContain('Rahima')->not->toContain('1988');
});

it('writes nothing and no audit row when nothing changed', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $person->forceFill(['upazila_id' => AccountsFlowsFixtures::upazila(), 'completeness_pct' => 100])->save();
    PeopleFixtures::web($user);
    $before = PeopleFixtures::version($person);

    PeopleFixtures::form('put', "/app/people/{$person->id}/profile", prfForm($person->refresh()))->assertStatus(303);

    expect(PeopleFixtures::version($person))->toBe($before)->and(AccessFixtures::audits('person.updated'))->toBe([]);
});

it('takes a name in any script and refuses other signs', function (string $name, bool $ok): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);

    $answer = PeopleFixtures::form('put', "/app/people/{$person->id}/profile", prfForm($person, ['name' => $name]));

    expect($person->fresh()->display_name)->toBe($ok ? $name : 'Rahima Begum')
        ->and(array_keys(PeopleFixtures::errors($answer)))->toBe($ok ? [] : ['name']);
})->with([
    'Bangla' => ['রহিমা বেগম', true],
    'Bangla with a joiner' => ["র\u{200D}্যাব মোঃ আলী", true],
    'dots and a hyphen' => ['Md. Abdul-Karim', true],
    'one letter' => ['A', true],
    'empty' => ['', false],
    'spaces only' => ['   ', false],
    'digits' => ['Rahima 2', false],
    'markup' => ['<b>Rahima</b>', false],
    'a dot only' => ['.', false],
    '101 letters' => [str_repeat('a', 101), false],
]);

it('refuses a birth date in the future, over 120 years ago or not a date, on its field', function (string $typed): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);

    $answer = PeopleFixtures::form('put', "/app/people/{$person->id}/profile", prfForm($person, ['birth_date' => $typed]));

    expect(array_keys(PeopleFixtures::errors($answer)))->toBe(['birth_date'])
        ->and(CarbonImmutable::parse((string) $person->fresh()->birth_date)->format('Y-m-d'))->toBe('1990-04-12');
})->with(['tomorrow' => ['16/01/2027'], 'too old' => ['14/01/1907'], 'not a day' => ['31/02/2000'], 'API form on the web' => ['2000-02-01']]);

it('refuses an own birth date under the own-account age only when the birth date itself changes', function (): void {
    $years = app(SettingsService::class)->int('accounts.own_account_age');
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);

    $young = PeopleFixtures::form('put', "/app/people/{$person->id}/profile", prfForm($person, ['birth_date' => '01/01/2015']));

    expect(PeopleFixtures::errors($young)['birth_date'])->toBe(Words::get('auth_errors.too_young', ['years' => $years]));

    // Someone who already has an account keeps saving other fields after the setting rose above their age.
    DB::table('persons')->where('id', $person->id)->update(['birth_date' => '2015-01-01']);
    PeopleFixtures::form('put', "/app/people/{$person->id}/profile", prfForm($person->refresh(), ['name' => 'Rahima Khatun']))
        ->assertSessionHasNoErrors();

    expect($person->fresh()->display_name)->toBe('Rahima Khatun');
});

it('takes any upazila, outside coverage too, and refuses an id that is not one', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);
    // Every seeded upazila is in coverage, so the one picked here is switched off first.
    $outside = AccountsFlowsFixtures::upazila();
    DB::table('areas')->where('id', $outside)->update(['in_coverage' => false]);
    $district = (string) DB::table('areas')->where('level', 'district')->value('id');

    PeopleFixtures::form('put', "/app/people/{$person->id}/profile", prfForm($person, ['upazila_id' => $outside]))->assertSessionHasNoErrors();
    expect($person->fresh()->upazila_id)->toBe($outside);

    foreach ([$district, (string) Str::uuid7(), 'Savar'] as $wrong) {
        $answer = PeopleFixtures::form('put', "/app/people/{$person->id}/profile", prfForm($person->refresh(), ['upazila_id' => $wrong]));
        expect(array_keys(PeopleFixtures::errors($answer)))->toBe(['upazila_id']);
    }
    expect($person->fresh()->upazila_id)->toBe($outside);
});

it('counts the completeness over the required fields of the setting and names the missing ones', function (): void {
    prfRequired(['name', 'birth_date', 'sex', 'area', 'blood_group', 'preferred_language']);
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);

    PeopleFixtures::form('put', "/app/people/{$person->id}/profile", prfForm($person, ['blood_group' => null]))->assertSessionHasNoErrors();
    [, $props] = PeopleFixtures::page('/app/account');

    // 5 of 6 filled, integer division.
    expect($person->fresh()->completeness_pct)->toBe(83)
        ->and($props['person']['completenessPct'])->toBe(83)
        ->and($props['person']['missingFields'])->toBe(['blood_group']);
});

it('refuses a stale save of the web form and sends the browser back to the page of the form', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);
    $form = prfForm($person, ['name' => 'Rahima Old Tab']);
    PeopleFixtures::form('put', "/app/people/{$person->id}/profile", prfForm($person, ['name' => 'Rahima New Tab']))->assertSessionHasNoErrors();

    $stale = PeopleFixtures::form('put', "/app/people/{$person->id}/profile", $form);

    $stale->assertStatus(409)->assertHeader('X-Inertia-Redirect', url('/app/account'));
    expect($person->fresh()->display_name)->toBe('Rahima New Tab')
        ->and(array_keys(PeopleFixtures::errors($stale)))->toBe(['stale_write']);
});

it('refuses a save from a page opened before another writer changed the person', function (string $write): void {
    [, $holder] = PeopleFixtures::patient('Karim Ali');
    $group = PeopleFixtures::group($holder);
    $child = PeopleFixtures::dependant($group);
    PeopleFixtures::web($holder->user);
    $form = prfForm($child, ['name' => 'Old Page']);

    $write === 'correction'
        ? DB::table('persons')->where('id', $child->id)->update(['blood_group' => 'B+'])
        : DB::table('persons')->where('id', $child->id)->update(['deleted_at' => DB::raw('now()')]);
    if ($write === 'removal and restore') {
        DB::table('persons')->where('id', $child->id)->update(['deleted_at' => null]);
    }

    PeopleFixtures::form('put', "/app/people/{$child->id}/profile", $form)->assertStatus(409);
    expect($child->fresh()->display_name)->toBe('Tuni');
})->with(['correction', 'removal and restore']);

it('answers GET /me with the profile, the completeness, the missing fields and the roles', function (): void {
    [$user, $person] = PeopleFixtures::patient();

    $answer = PeopleFixtures::api('GET', '/api/v1/me', headers: PeopleFixtures::app($user))->assertOk();

    expect($answer->json('roles'))->toBe(['PAT'])
        ->and($answer->json('profile.id'))->toBe($person->id)
        ->and($answer->json('profile.name'))->toBe('Rahima Begum')
        ->and($answer->json('profile.birth_date'))->toBe('1990-04-12')
        // Three of the four required fields are there; the row still says what the last save computed (W8A-8).
        ->and($answer->json('profile.completeness_pct'))->toBe(75)
        ->and($answer->json('profile.missing_fields'))->toBe(['area'])
        ->and($answer->headers->get('ETag'))->toBe(PeopleFixtures::version($person))
        // No number, no NID and no hash in the answer.
        ->and((string) $answer->getContent())->not->toContain(substr((string) $user->phone_enc, -8))->not->toContain('hash');
});

it('needs If-Match on both PATCH routes: none 428, an old one 412, the current one passes with the new ETag', function (string $route): void {
    [$user, $own] = PeopleFixtures::patient();
    $group = PeopleFixtures::group($own);
    $person = $route === 'own' ? $own : PeopleFixtures::dependant($group);
    $url = $route === 'own' ? '/api/v1/me/profile' : "/api/v1/profiles/{$person->id}";
    $headers = PeopleFixtures::app($user);
    $old = PeopleFixtures::version($person);
    // The managed child stays a child: a birth date of an adult would ask for the declaration (M1).
    $birth = $route === 'own' ? '1991-01-02' : '2019-01-02';

    PeopleFixtures::api('PATCH', $url, ['name' => 'No Header'], $headers)->assertStatus(428)->assertJsonPath('code', 'precondition_required');
    expect($person->fresh()->display_name)->toBe($person->display_name);

    $saved = PeopleFixtures::api('PATCH', $url, ['name' => 'First Save', 'birth_date' => $birth], ['If-Match' => $old, ...$headers])->assertOk();
    expect($saved->json('name'))->toBe('First Save')
        ->and($saved->json('birth_date'))->toBe($birth)
        ->and($saved->headers->get('ETag'))->toBe(PeopleFixtures::version($person))->not->toBe($old);

    PeopleFixtures::api('PATCH', $url, ['name' => 'Second Save'], ['If-Match' => $old, ...$headers])->assertStatus(412)->assertJsonPath('code', 'stale_write');
    expect($person->fresh()->display_name)->toBe('First Save');
})->with(['own', 'managed']);

it('answers a wrong field of the API with problem+json and the field name', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $headers = ['If-Match' => PeopleFixtures::version($person), ...PeopleFixtures::app($user)];

    $answer = PeopleFixtures::api('PATCH', '/api/v1/me/profile', ['blood_group' => 'C+', 'sex' => 'unknown'], $headers)->assertStatus(422);

    expect($answer->json('code'))->toBe('validation_failed')->and(array_keys($answer->json('errors')))->toEqualCanonicalizing(['blood_group', 'sex']);
});

it('lets a family manager open and save a dependant, and writes who was acted for', function (): void {
    [$user, $holder] = PeopleFixtures::patient('Karim Ali');
    $group = PeopleFixtures::group($holder);
    $child = PeopleFixtures::dependant($group, 'Tuni', '2020-05-01');
    PeopleFixtures::web($user);

    [$component, $props] = PeopleFixtures::page("/app/people/{$child->id}");
    expect($component)->toBe('patient/account/family-member')
        ->and(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['membership'])->toMatchArray(['groupId' => $group->id, 'role' => 'dependant', 'relationship' => 'daughter'])
        ->and($props['person']['birthDate'])->toBe('2020-05-01');

    // A child's birth date under the own-account age is right for a dependant.
    PeopleFixtures::form('put', "/app/people/{$child->id}/profile", prfForm($child, ['name' => 'Tuni Akter', 'birth_date' => '02/05/2020']), "/app/people/{$child->id}")
        ->assertSessionHasNoErrors();

    expect($child->fresh()->display_name)->toBe('Tuni Akter');
    ActingFor::assertAuditedActingFor($child->id, 'person.updated');
});

it('answers 404 for a person the viewer has nothing on, on every person route', function (string $method, string $path, string $side): void {
    [$user] = PeopleFixtures::patient();
    [, $stranger] = PeopleFixtures::patient('Stranger');
    foreach ([$stranger->id, (string) Str::uuid7()] as $id) {
        $url = str_replace('{id}', $id, $path);
        if ($side === 'web') {
            PeopleFixtures::web($user);
            $answer = $method === 'get' ? PeopleFixtures::visit($url) : PeopleFixtures::form($method, $url, prfForm($stranger));
        } else {
            $answer = PeopleFixtures::api($method, $url, ['name' => 'Taken'], ['If-Match' => PeopleFixtures::version($stranger), ...PeopleFixtures::app($user)]);
        }
        $answer->assertNotFound();
    }
    expect($stranger->fresh()->display_name)->toBe('Stranger');
})->with([
    'page' => ['get', '/app/people/{id}', 'web'],
    'save' => ['put', '/app/people/{id}/profile', 'web'],
    'API read' => ['get', '/api/v1/profiles/{id}', 'api'],
    'API save' => ['patch', '/api/v1/profiles/{id}', 'api'],
]);

it('binds the person page and its API twin under the profile scope: a share of prescriptions only gets 404', function (): void {
    [$viewer, $viewerPerson] = PeopleFixtures::patient('Karim Ali');
    [$owner, $ownerPerson] = PeopleFixtures::patient('Salma Ali');
    $group = PeopleFixtures::group($viewerPerson);
    PeopleFixtures::adult($group, $ownerPerson);
    $grant = fn (string $scope): AccessGrant => AccessGrant::factory()->create([
        'person_id' => $ownerPerson->id, 'grantee_type' => 'user', 'grantee_id' => $viewer->id, 'scope' => $scope,
        'valid_from' => CarbonImmutable::now()->subHour(), 'granted_by' => $owner->id,
    ]);
    $grant('prescriptions');

    PeopleFixtures::web($viewer);
    PeopleFixtures::visit("/app/people/{$ownerPerson->id}")->assertNotFound();
    PeopleFixtures::api('GET', "/api/v1/profiles/{$ownerPerson->id}", headers: PeopleFixtures::app($viewer))->assertNotFound();

    $grant('profile');
    PeopleFixtures::api('GET', "/api/v1/profiles/{$ownerPerson->id}", headers: PeopleFixtures::app($viewer))->assertOk();
});

it('refuses a manager without the acting-for permission', function (): void {
    [$user, $holder] = PeopleFixtures::patient('Karim Ali');
    $child = PeopleFixtures::dependant(PeopleFixtures::group($holder));
    DB::table('user_roles')->where('user_id', $user->id)
        ->where('role_id', DB::table('roles')->where('code', 'FAD')->value('id'))->update(['revoked_at' => CarbonImmutable::now()]);
    PeopleFixtures::web($user);

    PeopleFixtures::visit("/app/people/{$child->id}")->assertNotFound();
});

it('lists the people an app user may open, own person first, with their scopes, paged', function (): void {
    [$user, $own] = PeopleFixtures::patient('Karim Ali');
    $child = PeopleFixtures::dependant(PeopleFixtures::group($own));
    [, $cared] = PeopleFixtures::patient('Old Aunt');
    $headers = PeopleFixtures::app($user);

    $answer = PeopleFixtures::api('GET', '/api/v1/profiles', headers: $headers)->assertOk();
    expect($answer->json('data.*.id'))->toBe([$own->id, $child->id])
        ->and($answer->json('data.0.basis'))->toBe('own')
        ->and($answer->json('data.1.basis'))->toBe('family_manager')
        ->and($answer->json('data.*.id'))->not->toContain($cared->id);

    $caregiver = ActingFor::asCaregiver($cared, ['bookings']);
    $answer = PeopleFixtures::api('GET', '/api/v1/profiles', headers: PeopleFixtures::app($caregiver))->assertOk();
    expect($answer->json('data.1.id'))->toBe($cared->id)
        ->and($answer->json('data.1.basis'))->toBe('caregiver')
        ->and($answer->json('data.1.scopes'))->toBe(['bookings', 'profile'])
        ->and(PeopleFixtures::api('GET', '/api/v1/profiles?limit=1', headers: PeopleFixtures::app($caregiver))->json('data'))->toHaveCount(1);
});

it('loads the profile page in a fixed number of queries, whatever the lists hold', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);
    $count = function (): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        PeopleFixtures::visit('/app/account')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $count();
    $empty = $count();
    foreach (range(1, 5) as $i) {
        DB::table('person_allergies')->insert(['person_id' => $person->id, 'substance' => "S{$i}", 'recorded_by' => $user->id, 'source' => 'patient']);
        DB::table('person_conditions')->insert(['person_id' => $person->id, 'text_enc' => encrypt("C{$i}", false), 'status' => 'active', 'recorded_by' => $user->id]);
    }

    // The recorders' kinds of the conditions are one query more, never one a row.
    expect($count())->toBeLessThanOrEqual($empty + 1);
});

it('saves an upazila outside coverage (BR-14): one switched off first, for every seeded one is in coverage', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);
    $outside = AccountsFlowsFixtures::upazila();
    DB::table('areas')->where('id', $outside)->update(['in_coverage' => false]);

    PeopleFixtures::form('put', "/app/people/{$person->id}/profile", prfForm($person, ['upazila_id' => $outside]))->assertSessionHasNoErrors();

    expect($person->fresh()->upazila_id)->toBe($outside);
});
