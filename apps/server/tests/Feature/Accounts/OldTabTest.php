<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\ActingFor;
use Tests\Support\PeopleFixtures;

/*
 * Finding 4 of the final walk of WP-08: a button in an old tab, on a member or a link that is gone meanwhile, threw the
 * person out to a bare 404. A web form goes back to the list with one sentence. An id of a stranger and an id nobody has
 * get the very same answer. A page that is opened, and the app, keep their 404.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

function otbBack(TestResponse $answer, string $list): void
{
    $answer->assertStatus(303)->assertRedirect($list);
    expect(PeopleFixtures::errors($answer))->toBe(['form' => __('accounts_errors.list_changed')]);
}

/** Rahima handed her family to Kamal; Nadia is an adult of it. @return array{0: User, 1: FamilyGroup, 2: FamilyMember} */
function otbHandedOver(): array
{
    [$rahima, $own] = PeopleFixtures::patient();
    $group = PeopleFixtures::group($own);
    $kamal = PeopleFixtures::adult($group, PeopleFixtures::patient('Kamal')[1]);
    $nadia = PeopleFixtures::adult($group, PeopleFixtures::patient('Nadia')[1]);
    PeopleFixtures::web($rahima, stepUp: true);
    PeopleFixtures::form('post', "/app/family/{$group->id}/holder", ['member_id' => $kamal->id], '/app/family')->assertSessionHasNoErrors();
    PeopleFixtures::web($rahima->refresh(), stepUp: true);

    return [$rahima, $group, $nadia];
}

/** Rahima cares for nobody; Farida is her caregiver. @return array{0: User, 1: CaregiverLink} */
function otbCaregiver(): array
{
    [$rahima, $own] = PeopleFixtures::patient();
    $farida = ActingFor::asCaregiver($own, ['bookings']);
    PeopleFixtures::web($rahima, stepUp: true);

    return [$rahima, CaregiverLink::query()->where('caregiver_user_id', $farida->id)->sole()];
}

it('brings the old holder back to the family page with one sentence, and removes nobody', function (): void {
    [, $group, $nadia] = otbHandedOver();

    otbBack(PeopleFixtures::form('delete', "/app/family/{$group->id}/members/{$nadia->id}", [], '/app/family'), '/app/family');

    expect($nadia->refresh()->left_at)->toBeNull();
    // The sentence is on the page that opens.
    expect(data_get(PeopleFixtures::visit('/app/family')->assertOk()->viewData('page'), 'props.errors.form'))->toBe(__('accounts_errors.list_changed'));
});

it('does the same for every button of the family page', function (string $method, string $path, array $body): void {
    [, $group, $nadia] = otbHandedOver();
    $url = strtr("/app/family/{group}/{$path}", ['{group}' => $group->id, '{member}' => $nadia->id, '{id}' => (string) Str::uuid7()]);

    otbBack(PeopleFixtures::form($method, $url, array_map(fn (mixed $value): mixed => $value === '{member}' ? $nadia->id : $value, $body), '/app/family'), '/app/family');
})->with([
    'hand over' => ['post', 'holder', ['member_id' => '{member}']],
    'invite an adult' => ['post', 'invitations', ['phone' => '01711000321', 'confirmed' => true, 'relationship' => 'spouse']],
    'cancel an invitation' => ['delete', 'invitations/{id}', []],
    'remove a dependant' => ['delete', 'dependants/{id}', []],
    'bring a dependant back' => ['post', 'dependants/{id}/restore', []],
]);

it('brings somebody back to the caregivers page after the link was removed in another tab', function (): void {
    [, $link] = otbCaregiver();
    $url = "/app/caregiver-links/{$link->id}";
    PeopleFixtures::form('delete', $url, [], $url)->assertRedirect('/app/caregivers')->assertSessionHasNoErrors();

    otbBack(PeopleFixtures::form('put', $url, ['scopes' => ['bookings', 'consults']], $url), '/app/caregivers');
    otbBack(PeopleFixtures::form('delete', $url, [], $url), '/app/caregivers');
});

it('brings somebody back to the family page from the record of a child who was removed in another tab', function (string $method, string $path, array $body): void {
    [$rahima, $own] = PeopleFixtures::patient();
    $group = PeopleFixtures::group($own);
    $tuni = PeopleFixtures::dependant($group);
    PeopleFixtures::web($rahima, stepUp: true);
    PeopleFixtures::form('delete', "/app/family/{$group->id}/dependants/".FamilyMember::query()->where('person_id', $tuni->id)->sole()->id, [], '/app/family')->assertSessionHasNoErrors();
    PeopleFixtures::web($rahima->refresh(), stepUp: true);

    otbBack(PeopleFixtures::form($method, strtr("/app/people/{$tuni->id}/{$path}", ['{id}' => (string) Str::uuid7()]), $body, "/app/people/{$tuni->id}"), '/app/family');
})->with([
    'save the profile' => ['put', 'profile', ['display_name' => 'Tuni']],
    'save the NID' => ['put', 'identity', ['nid' => '1234567890']],
    'pick the child' => ['post', 'pick', []],
    'add an allergy' => ['post', 'allergies', ['substance' => 'Penicillin', 'severity' => 'mild']],
    'remove an allergy' => ['delete', 'allergies/{id}', []],
    'remove a condition' => ['delete', 'conditions/{id}', []],
]);

it('brings somebody back to the record after an allergy or a condition was removed in another tab', function (string $method, string $path, array $body): void {
    [$rahima, $own] = PeopleFixtures::patient();
    PeopleFixtures::web($rahima, stepUp: true);

    otbBack(PeopleFixtures::form($method, strtr("/app/people/{$own->id}/{$path}", ['{id}' => (string) Str::uuid7()]), $body), "/app/people/{$own->id}");
    PeopleFixtures::visit("/app/people/{$own->id}")->assertOk();
})->with([
    'change an allergy' => ['put', 'allergies/{id}', ['substance' => 'Penicillin', 'severity' => 'mild']],
    'remove an allergy' => ['delete', 'allergies/{id}', []],
    'change a condition' => ['put', 'conditions/{id}', ['condition' => 'Asthma', 'status' => 'active']],
    'remove a condition' => ['delete', 'conditions/{id}', []],
]);

it('gives the same answer for the id of a stranger and for an id nobody has', function (): void {
    [, $group, $nadia] = otbHandedOver();
    [, $link] = otbCaregiver();
    PeopleFixtures::web(PeopleFixtures::patient('Stranger')[0], stepUp: true);
    [$none, $other] = [(string) Str::uuid7(), (string) Str::uuid7()];
    $answer = function (string $method, string $url, array $body = []): array {
        $got = PeopleFixtures::form($method, $url, $body, '/app/account');

        return [$got->status(), $got->headers->get('Location'), PeopleFixtures::errors($got)];
    };

    $family = $answer('delete', "/app/family/{$group->id}/members/{$nadia->id}");
    expect($family)->toBe($answer('delete', "/app/family/{$none}/members/{$other}"))->and($family[0])->toBe(303)
        ->and($answer('put', "/app/caregiver-links/{$link->id}", ['scopes' => ['bookings']]))->toBe($answer('put', "/app/caregiver-links/{$none}", ['scopes' => ['bookings']]))
        ->and($answer('delete', "/app/caregiver-links/{$link->id}"))->toBe($answer('delete', "/app/caregiver-links/{$none}"))
        ->and($link->refresh()->status)->toBe('active')->and($nadia->refresh()->left_at)->toBeNull();
});

it('keeps the 404 of a page that is opened and of the app', function (): void {
    [$rahima, $link] = otbCaregiver();
    $none = (string) Str::uuid7();
    PeopleFixtures::visit("/app/caregiver-links/{$none}")->assertNotFound();
    PeopleFixtures::visit("/app/family/{$none}/dependants/new")->assertNotFound();

    $app = PeopleFixtures::app($rahima, stepUp: true);
    PeopleFixtures::api('DELETE', "/api/v1/caregiver-links/{$none}", [], $app)->assertNotFound();
    PeopleFixtures::api('PATCH', "/api/v1/caregiver-links/{$none}", ['scopes' => ['bookings']], $app)->assertNotFound();
    expect($link->refresh()->status)->toBe('active');
});
