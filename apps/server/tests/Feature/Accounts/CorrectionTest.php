<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decision 32 (group D1): operations fix the profile fields of a correction request, together with the step
 * they choose. The same rules as the profile form: the version the values were typed on, the birth date rules, the
 * completeness, one audit row that names the request. The area and the health rows are not theirs to change.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->ops = AccessFixtures::staff(['OPS'], 'Ops One');
});

/** A correction in progress about $person. */
function corRequest(Person $person, string $requestedBy, string $type = 'correction'): DataRightsRequest
{
    $request = DataRightsRequest::factory()->create(['person_id' => $person->id, 'requested_by' => $requestedBy, 'type' => $type, 'details_enc' => 'It is wrong']);
    $request->forceFill(['status' => 'in_progress'])->save();

    return $request;
}

/** What the page sends when a field was changed: all five fields, as they stand, with the changes. @param array<string, mixed> $changes */
function corSend(DataRightsRequest $request, Person $person, array $changes, string $status = 'done', ?string $version = null): TestResponse
{
    return test()->patchJson("/admin/data-requests/{$request->id}", [
        'status' => $status, 'note' => '', 'outcome' => 'We corrected it',
        'name' => $person->display_name, 'birth_date' => $person->birth_date?->format('Y-m-d'), 'sex' => $person->sex,
        'preferred_language' => $person->preferred_language, 'blood_group' => $person->blood_group,
        'version' => $version ?? PeopleFixtures::version($person), ...$changes,
    ]);
}

it('corrects the fields and closes the request in one save, with the request named in the trail of the person', function (): void {
    [$user, $person] = PeopleFixtures::patient('Rahima Begom');
    $request = corRequest($person, $user->id);
    $before = PeopleFixtures::version($person);
    RightsFixtures::panel($this->ops);

    corSend($request, $person, ['name' => "  Rahima   Begum\u{2019}s ", 'blood_group' => 'B+'])->assertStatus(303);

    $person->refresh();
    $audit = AccessFixtures::audits('person.updated');
    expect($person->display_name)->toBe("Rahima Begum's")
        ->and($person->blood_group)->toBe('B+')
        ->and(PeopleFixtures::version($person))->not->toBe($before)
        ->and($request->refresh()->status)->toBe('done')
        ->and($request->outcome_enc)->toBe('We corrected it')
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->reason)->toBe("data request {$request->id}")
        ->and($audit[0]->actor_user_id)->toBe($this->ops->id)
        ->and(array_keys(json_decode((string) $audit[0]->after, true)))->toContain('display_name', 'blood_group')
        ->and(array_keys(json_decode((string) $audit[0]->after, true)))->not->toContain('sex')
        ->and(RightsFixtures::auditText('person.updated'))->not->toContain('Rahima')
        ->and(AccessFixtures::notices($user, 'accounts.data_request_updated'))->toBe(1);
});

it('refuses values typed on an older version, and changes neither the person nor the request', function (): void {
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    $request = corRequest($person, $user->id);
    $old = PeopleFixtures::version($person);
    PeopleFixtures::web($user);
    PeopleFixtures::form('put', "/app/people/{$person->id}/profile", ['name' => 'Rahima Khatun', 'version' => $old], '/app/account')->assertStatus(303)->assertSessionHasNoErrors();
    RightsFixtures::panel($this->ops);

    corSend($request, $person, ['name' => 'Rahima Akter'], version: $old)->assertStatus(409)->assertJsonPath('code', 'stale_write');

    expect($person->refresh()->display_name)->toBe('Rahima Khatun')
        ->and($request->refresh()->status)->toBe('in_progress')
        ->and($request->outcome_enc)->toBeNull();
});

it('writes nothing to a person whose fields are sent unchanged', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = corRequest($person, $user->id);
    $before = PeopleFixtures::version($person);
    RightsFixtures::panel($this->ops);

    corSend($request, $person, [])->assertStatus(303);

    expect(AccessFixtures::audits('person.updated'))->toHaveCount(0)
        ->and(PeopleFixtures::version($person))->toBe($before)
        ->and($request->refresh()->status)->toBe('done');
});

it('keeps the birth date rules', function (string $case, ?string $birthDate, ?string $code): void {
    [$user, , , $child] = RightsFixtures::family();
    $person = $case === 'dependant' ? $child : Person::query()->where('user_id', $user->id)->sole();
    $request = corRequest($person, $user->id);
    RightsFixtures::panel($this->ops);

    $answer = corSend($request, $person, ['birth_date' => $birthDate])->assertStatus(422)->assertJsonStructure(['errors' => ['birth_date']]);

    if ($code !== null) {
        $answer->assertJsonPath('code', $code);
    }
    expect($person->refresh()->birth_date?->format('Y-m-d'))->toBe($case === 'dependant' ? '2020-05-01' : '1990-04-12')
        ->and($request->refresh()->status)->toBe('in_progress');
})->with([
    'in the future' => ['dependant', '2030-01-01', null],
    'taken away' => ['dependant', null, 'birth_date_impossible'],
    'an adult dependant nobody declared for' => ['dependant', '2000-01-01', 'correction_needs_declaration'],
    'an account holder made a child' => ['own', '2020-01-01', null],
]);

it('corrects the birth date of a dependant who stays a child', function (): void {
    [$user, , , $child] = RightsFixtures::family();
    $request = corRequest($child, $user->id);
    RightsFixtures::panel($this->ops);

    corSend($request, $child, ['birth_date' => '2019-05-01'])->assertStatus(303);

    expect($child->refresh()->birth_date?->format('Y-m-d'))->toBe('2019-05-01')
        ->and(AccessFixtures::notices($user, 'accounts.data_request_updated'))->toBe(1);
});

it('refuses corrected fields with a refusal, and on a request that is not a correction', function (): void {
    [$user, $person] = PeopleFixtures::patient('Rahima Begum');
    $correction = corRequest($person, $user->id);
    $deletion = corRequest($person, $user->id, 'deletion');
    RightsFixtures::panel($this->ops);

    corSend($correction, $person, ['name' => 'Other Name'], 'refused')->assertStatus(422)->assertJsonPath('code', 'correction_with_refusal');
    corSend($deletion, $person, ['name' => 'Other Name'], 'waiting_patient')->assertStatus(422)->assertJsonPath('code', 'field_not_allowed');

    expect($person->refresh()->display_name)->toBe('Rahima Begum')
        ->and($correction->refresh()->status)->toBe('in_progress')
        ->and($deletion->refresh()->status)->toBe('in_progress');
});

it('leaves the area alone, and refuses a blood group or a name that is none', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = corRequest($person, $user->id);
    $area = DB::table('persons')->where('id', $person->id)->value('upazila_id');
    RightsFixtures::panel($this->ops);

    corSend($request, $person, ['blood_group' => 'C+'])->assertStatus(422)->assertJsonStructure(['errors' => ['blood_group']]);
    corSend($request, $person, ['name' => '12345'])->assertStatus(422)->assertJsonStructure(['errors' => ['name']]);
    corSend($request, $person, ['name' => 'Rahima Akter', 'upazila_id' => '01900000-0000-7000-8000-000000000001'])->assertStatus(303);

    expect(DB::table('persons')->where('id', $person->id)->value('upazila_id'))->toBe($area)
        ->and($person->refresh()->display_name)->toBe('Rahima Akter');
});
