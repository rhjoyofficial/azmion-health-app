<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PersonAllergy;
use App\Modules\Accounts\Models\PersonCondition;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\ActingFor;
use Tests\Support\FactorsFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 9: a person or their family manager adds, changes and removes the allergies and conditions they
 * wrote themselves; rows of a doctor or an import belong to the clinical record and are read-only here. Every row is
 * reached through its person: a stranger's row under the own person id answers 404 (decision 40).
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** The url, the form and the table of each of the two kinds. @return array{0: string, 1: array<string, mixed>, 2: string} */
function alcKind(string $kind): array
{
    return $kind === 'allergies'
        ? ['allergies', ['substance' => 'Penicillin', 'generic_name' => 'penicillin', 'reaction' => 'Skin rash', 'severity' => 'severe'], 'person_allergies']
        : ['conditions', ['condition' => 'High blood pressure', 'onset_date' => '05/02/2020', 'status' => 'active'], 'person_conditions'];
}

/** A row of the kind on $person, written by $by. */
function alcRow(string $kind, Person $person, User $by, array $extra = []): string
{
    return $kind === 'allergies'
        ? PersonAllergy::factory()->create(['person_id' => $person->id, 'recorded_by' => $by->id, ...$extra])->id
        : PersonCondition::factory()->create(['person_id' => $person->id, 'recorded_by' => $by->id, ...$extra])->id;
}

it('adds, changes and removes an allergy, the reaction encrypted, each with an audit row', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);
    $url = "/app/people/{$person->id}/allergies";

    PeopleFixtures::form('post', $url, alcKind('allergies')[1])->assertStatus(303)->assertSessionHasNoErrors();
    $row = PersonAllergy::query()->sole();
    expect($row->only(['person_id', 'substance', 'substance_generic', 'reaction_enc', 'severity', 'recorded_by', 'source']))->toBe([
        'person_id' => $person->id, 'substance' => 'Penicillin', 'substance_generic' => 'penicillin', 'reaction_enc' => 'Skin rash',
        'severity' => 'severe', 'recorded_by' => $user->id, 'source' => 'patient',
    ])->and((string) DB::table('person_allergies')->value('reaction_enc'))->not->toContain('rash');

    PeopleFixtures::form('put', "{$url}/{$row->id}", ['substance' => 'Prawn', 'generic_name' => '', 'reaction' => '', 'severity' => 'mild'])
        ->assertStatus(303)->assertSessionHasNoErrors();
    expect($row->refresh()->only(['substance', 'substance_generic', 'reaction_enc', 'severity']))
        ->toBe(['substance' => 'Prawn', 'substance_generic' => null, 'reaction_enc' => null, 'severity' => 'mild']);

    PeopleFixtures::form('delete', "{$url}/{$row->id}")->assertStatus(303);
    expect(PersonAllergy::query()->count())->toBe(0);
    foreach (['allergy.added', 'allergy.updated', 'allergy.removed'] as $action) {
        $audits = AccessFixtures::audits($action);
        expect($audits)->toHaveCount(1)->and($audits[0]->subject_id)->toBe($row->id)
            ->and($audits[0]->before.$audits[0]->after)->not->toContain('Penicillin')->not->toContain('Prawn')->not->toContain('rash');
    }
});

it('adds, changes and removes a condition, the text encrypted, each with an audit row', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);
    $url = "/app/people/{$person->id}/conditions";

    PeopleFixtures::form('post', $url, alcKind('conditions')[1])->assertStatus(303)->assertSessionHasNoErrors();
    $row = PersonCondition::query()->sole();
    expect($row->text_enc)->toBe('High blood pressure')
        ->and(CarbonImmutable::parse((string) $row->onset_on)->format('Y-m-d'))->toBe('2020-02-05')
        ->and($row->status)->toBe('active')
        ->and($row->recorded_by)->toBe($user->id)
        ->and((string) DB::table('person_conditions')->value('text_enc'))->not->toContain('pressure');

    PeopleFixtures::form('put', "{$url}/{$row->id}", ['condition' => 'Asthma', 'onset_date' => null, 'status' => 'resolved'])->assertSessionHasNoErrors();
    expect($row->refresh()->text_enc)->toBe('Asthma')->and($row->onset_on)->toBeNull()->and($row->status)->toBe('resolved');

    PeopleFixtures::form('delete', "{$url}/{$row->id}")->assertStatus(303);
    expect(PersonCondition::query()->count())->toBe(0);
    foreach (['condition.added', 'condition.updated', 'condition.removed'] as $action) {
        $audits = AccessFixtures::audits($action);
        expect($audits)->toHaveCount(1)->and($audits[0]->before.$audits[0]->after)->not->toContain('Asthma')->not->toContain('pressure');
    }
});

it('shows what was saved on the profile page, with the links to change it', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);
    PeopleFixtures::form('post', "/app/people/{$person->id}/allergies", alcKind('allergies')[1]);
    PeopleFixtures::form('post', "/app/people/{$person->id}/conditions", alcKind('conditions')[1]);

    [, $props] = PeopleFixtures::page('/app/account');
    $allergy = $props['person']['allergies'][0];
    $condition = $props['person']['conditions'][0];

    expect($allergy)->toMatchArray(['substance' => 'Penicillin', 'genericName' => 'penicillin', 'reaction' => 'Skin rash', 'severity' => 'severe', 'source' => 'patient'])
        ->and($allergy['updateUrl'])->toBe("/app/people/{$person->id}/allergies/{$allergy['id']}")
        ->and($condition)->toMatchArray(['condition' => 'High blood pressure', 'onsetDate' => '2020-02-05', 'status' => 'active', 'source' => 'patient'])
        ->and($condition['removeUrl'])->toBe("/app/people/{$person->id}/conditions/{$condition['id']}");
});

it('refuses wrong fields, each on its own name', function (string $kind, array $change, string $field): void {
    [$user, $person] = PeopleFixtures::patient();
    PeopleFixtures::web($user);
    [$path, $form, $table] = alcKind($kind);

    $answer = PeopleFixtures::form('post', "/app/people/{$person->id}/{$path}", array_replace($form, $change));

    expect(array_keys(PeopleFixtures::errors($answer)))->toBe([$field])->and(DB::table($table)->count())->toBe(0);
})->with([
    'no substance' => ['allergies', ['substance' => ' '], 'substance'],
    'long substance' => ['allergies', ['substance' => str_repeat('a', 101)], 'substance'],
    'long generic' => ['allergies', ['generic_name' => str_repeat('a', 101)], 'generic_name'],
    'long reaction' => ['allergies', ['reaction' => str_repeat('a', 501)], 'reaction'],
    'unknown severity' => ['allergies', ['severity' => 'deadly'], 'severity'],
    'no condition' => ['conditions', ['condition' => ''], 'condition'],
    'long condition' => ['conditions', ['condition' => str_repeat('a', 501)], 'condition'],
    'onset in the future' => ['conditions', ['onset_date' => '16/01/2027'], 'onset_date'],
    'onset not a date' => ['conditions', ['onset_date' => 'last year'], 'onset_date'],
    'unknown status' => ['conditions', ['status' => 'cured'], 'status'],
]);

it('keeps the rows of a doctor read-only: no link on the page, 409 on a change', function (string $kind, string $method): void {
    [$user, $person] = PeopleFixtures::patient();
    $doctor = FactorsFixtures::user(['DOC']);
    $consult = Consult::factory()->create(['booking_id' => Booking::factory()->create(['person_id' => $person->id])->id]);
    $id = alcRow($kind, $person, $doctor, $kind === 'allergies' ? ['source' => 'doctor'] : ['consult_id' => $consult->id]);
    PeopleFixtures::web($user);
    [$path, $form, $table] = alcKind($kind);

    [, $props] = PeopleFixtures::page('/app/account');
    expect($props['person'][$path][0]['source'])->toBe('doctor')
        ->and($props['person'][$path][0]['updateUrl'])->toBeNull()
        ->and($props['person'][$path][0]['removeUrl'])->toBeNull();

    $answer = PeopleFixtures::form($method, "/app/people/{$person->id}/{$path}/{$id}", $form);
    expect(PeopleFixtures::errors($answer))->toBe(['form' => __('accounts_errors.record_read_only')])
        ->and(DB::table($table)->where('id', $id)->where('recorded_by', $doctor->id)->count())->toBe(1);
})->with(['allergies', 'conditions'])->with(['put', 'delete']);

it('answers the own person id with a stranger\'s row id like an id nobody has, back on the own record, and changes nothing', function (string $kind, string $method): void {
    [$user, $person] = PeopleFixtures::patient();
    [$other, $stranger] = PeopleFixtures::patient('Stranger');
    $id = alcRow($kind, $stranger, $other);
    PeopleFixtures::web($user);
    [$path, $form, $table] = alcKind($kind);
    $before = DB::table($table)->where('id', $id)->first();

    $answers = array_map(function (string $row) use ($method, $person, $path, $form): array {
        $answer = PeopleFixtures::form($method, "/app/people/{$person->id}/{$path}/{$row}", $form);

        return [$answer->status(), $answer->headers->get('Location'), PeopleFixtures::errors($answer)];
    }, [$id, (string) Str::uuid7()]);

    expect($answers[0])->toBe($answers[1])
        ->and($answers[0])->toBe([303, url("/app/people/{$person->id}"), ['form' => __('accounts_errors.list_changed')]])
        ->and(DB::table($table)->where('id', $id)->first())->toEqual($before);
})->with(['allergies', 'conditions'])->with(['put', 'delete']);

it('lets a family manager write for a dependant and audits who was acted for', function (string $kind): void {
    [$user, $holder] = PeopleFixtures::patient('Karim Ali');
    $child = PeopleFixtures::dependant(PeopleFixtures::group($holder));
    PeopleFixtures::web($user);
    [$path, $form, $table] = alcKind($kind);

    PeopleFixtures::form('post', "/app/people/{$child->id}/{$path}", $form)->assertSessionHasNoErrors();

    expect(DB::table($table)->where('person_id', $child->id)->where('recorded_by', $user->id)->count())->toBe(1);
    ActingFor::assertAuditedActingFor($child->id, $kind === 'allergies' ? 'allergy.added' : 'condition.added');
})->with(['allergies', 'conditions']);

it('is closed to a caregiver, also one who may read the rows', function (string $kind): void {
    [$owner, $person] = PeopleFixtures::patient();
    $id = alcRow($kind, $person, $owner);
    PeopleFixtures::web(ActingFor::asCaregiver($person, ['prescriptions', 'consults', 'act_for']));
    [$path, $form, $table] = alcKind($kind);

    PeopleFixtures::form('post', "/app/people/{$person->id}/{$path}", $form)->assertNotFound();
    PeopleFixtures::form('put', "/app/people/{$person->id}/{$path}/{$id}", $form)->assertNotFound();
    PeopleFixtures::form('delete', "/app/people/{$person->id}/{$path}/{$id}")->assertNotFound();
    expect(DB::table($table)->count())->toBe(1);
})->with(['allergies', 'conditions']);

it('keeps a condition a doctor wrote read-only, known by who recorded it (the table has no source column)', function (string $method): void {
    [$user, $person] = PeopleFixtures::patient();
    $id = alcRow('conditions', $person, FactorsFixtures::user(['DOC']));
    PeopleFixtures::web($user);

    [, $props] = PeopleFixtures::page('/app/account');
    expect($props['person']['conditions'][0])->toMatchArray(['source' => 'doctor', 'updateUrl' => null, 'removeUrl' => null]);

    $answer = PeopleFixtures::form($method, "/app/people/{$person->id}/conditions/{$id}", alcKind('conditions')[1]);
    expect(PeopleFixtures::errors($answer))->toBe(['form' => __('accounts_errors.record_read_only')])
        ->and(PersonCondition::query()->whereKey($id)->value('status'))->toBe('active');
})->with(['put', 'delete']);
