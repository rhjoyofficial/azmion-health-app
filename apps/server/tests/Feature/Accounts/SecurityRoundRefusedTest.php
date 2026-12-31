<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Tests\Support\AccessFixtures;
use Tests\Support\ActingFor;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

/*
 * Security review RW8A-SEC, "Routes with no test of a refused caller": each of them, with the wrong caller, and nothing
 * changed after it. Added cases: the checks were there before the tests.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/**
 * A holder, a second adult who manages nobody, a dependant with a caregiver, a removed dependant, and the two waiting
 * invitations of the holder.
 *
 * @return array{holder: User, adult: User, member: FamilyMember, group: FamilyGroup, child: Person, removed: Person, caregiver: User, link: CaregiverLink, family: AccountInvitation, care: AccountInvitation, codes: array<string, string>}
 */
function srfWorld(): array
{
    [$holder, $person] = PeopleFixtures::patient('Karim Ali');
    $group = PeopleFixtures::group($person);
    [$adult, $spouse] = PeopleFixtures::patient('Salma Ali');
    $member = PeopleFixtures::adult($group, $spouse, manages: false);
    $child = PeopleFixtures::dependant($group);
    $caregiver = ActingFor::asCaregiver($child, ['bookings', 'act_for']);
    $removed = PeopleFixtures::dependant($group, 'Rafi');
    $headers = PeopleFixtures::app($holder, stepUp: true);
    PeopleFixtures::api('DELETE', "/api/v1/profiles/{$removed->id}", [], $headers)->assertNoContent();
    $family = PeopleFixtures::api('POST', "/api/v1/families/{$group->id}/invitations", ['phone' => '01711000321', 'confirmed' => true, 'relationship' => 'sibling'], $headers)->assertCreated()->json();
    $care = PeopleFixtures::api('POST', "/api/v1/profiles/{$child->id}/caregiver-links", [
        'phone' => '01711000322', 'confirmed' => true, 'scopes' => ['bookings'], 'end_preset_days' => null, 'versions' => ['caregiver_link' => 2],
    ], $headers)->assertCreated()->json();

    return [
        'holder' => $holder, 'adult' => $adult, 'member' => $member, 'group' => $group, 'child' => $child, 'removed' => $removed, 'caregiver' => $caregiver,
        'link' => CaregiverLink::query()->where('person_id', $child->id)->sole(),
        'family' => AccountInvitation::query()->findOrFail($family['id']), 'care' => AccountInvitation::query()->findOrFail($care['id']),
        'codes' => ['family' => $family['code'], 'care' => $care['code']],
    ];
}

/** Everything a refused call could have changed. @return array<string, string> */
function srfState(): array
{
    $state = [];
    foreach (['persons', 'family_groups', 'family_members', 'account_invitations', 'caregiver_links', 'access_grants', 'consent_records', 'user_roles'] as $table) {
        $state[$table] = DB::table($table)->orderBy('id')->get()->toJson();
    }

    return $state;
}

it('refuses the wrong caller in the app and changes nothing', function (string $who, string $call): void {
    $world = srfWorld();
    $caller = $who === 'stranger' ? PeopleFixtures::patient('Stranger')[0] : $world[$who];
    $family = "/api/v1/families/{$world['group']->id}";
    [$method, $url, $data] = match ($call) {
        'remove a dependant' => ['DELETE', "/api/v1/profiles/{$world['child']->id}", []],
        'restore a dependant' => ['POST', "/api/v1/profiles/{$world['removed']->id}/restore", []],
        'invite an adult' => ['POST', "{$family}/invitations", ['phone' => '01711000323', 'confirmed' => true, 'relationship' => 'spouse']],
        'remove an adult' => ['DELETE', "{$family}/members/{$world['member']->id}", []],
        'hand over the family' => ['POST', "{$family}/holder", ['member_id' => $world['member']->id]],
        'accept a family invitation' => ['POST', "/api/v1/family-invitations/{$world['family']->id}/accept", ['code' => $world['codes']['family'], 'ticks' => ['family_membership'], 'versions' => ['family_membership' => 1]]],
        'decline a family invitation' => ['POST', "/api/v1/family-invitations/{$world['family']->id}/decline", []],
        'accept a caregiver invitation' => ['POST', "/api/v1/caregiver-links/{$world['care']->id}/accept", ['code' => $world['codes']['care'], 'ticks' => [], 'versions' => []]],
        'change a caregiver link' => ['PATCH', "/api/v1/caregiver-links/{$world['link']->id}", ['scopes' => ['bookings'], 'end_preset_days' => null]],
        'end a caregiver link' => ['DELETE', "/api/v1/caregiver-links/{$world['link']->id}", []],
    };
    $before = srfState();

    PeopleFixtures::api($method, $url, $data, PeopleFixtures::app($caller, stepUp: true))->assertNotFound();

    expect(srfState())->toBe($before);
})->with([
    ['stranger', 'remove a dependant'], ['caregiver', 'remove a dependant'], ['adult', 'remove a dependant'],
    ['stranger', 'restore a dependant'], ['caregiver', 'restore a dependant'], ['adult', 'restore a dependant'],
    ['stranger', 'invite an adult'], ['adult', 'invite an adult'],
    ['stranger', 'remove an adult'], ['caregiver', 'remove an adult'],
    ['stranger', 'hand over the family'], ['adult', 'hand over the family'],
    ['stranger', 'accept a family invitation'], ['holder', 'accept a family invitation'],
    ['stranger', 'decline a family invitation'], ['holder', 'decline a family invitation'],
    ['stranger', 'accept a caregiver invitation'], ['holder', 'accept a caregiver invitation'],
    ['stranger', 'change a caregiver link'], ['caregiver', 'change a caregiver link'], ['adult', 'change a caregiver link'],
    ['stranger', 'end a caregiver link'], ['adult', 'end a caregiver link'],
]);

it('lets only the managing side cancel a waiting caregiver invitation, and only one of that person', function (string $who): void {
    $world = srfWorld();
    $caller = $who === 'stranger' ? PeopleFixtures::patient('Stranger')[0] : $world[$who];
    // The holder manages both persons, so for them only the pair in the URL is wrong.
    $person = $who === 'holder' ? Person::query()->where('user_id', $world['holder']->id)->sole() : $world['child'];
    PeopleFixtures::web($caller, stepUp: true);

    PeopleFixtures::form('delete', "/app/people/{$person->id}/caregiver-invitations/{$world['care']->id}")->assertNotFound();
    expect($world['care']->refresh()->status)->toBe('pending');

    PeopleFixtures::web($world['holder']);
    PeopleFixtures::form('delete', "/app/people/{$world['child']->id}/caregiver-invitations/{$world['care']->id}")->assertStatus(303);
    expect($world['care']->refresh()->status)->not->toBe('pending');
})->with(['caregiver', 'stranger', 'adult', 'holder']);

it('sends a guest of a page without a person to the sign-in', function (string $url): void {
    $this->get($url)->assertRedirect('/app/sign-in');
})->with(['/app/invitations', '/app/caregivers', '/app/family/invite', '/app/family/dependants/new']);

it('refuses the doctor app token on every patient route of the app', function (): void {
    [$user] = PeopleFixtures::patient();
    $headers = ['Authorization' => 'Bearer '.FlowsFixtures::bareToken($user, ['app:doctor']), 'Accept-Language' => 'en'];
    $routes = collect(Route::getRoutes()->getRoutes())->filter(fn (RoutingRoute $route): bool => in_array(CheckForAnyAbility::class.':app:patient', $route->gatherMiddleware(), true));
    $names = $routes->map(fn (RoutingRoute $route): string => (string) $route->getName())->all();
    expect($names)->toContain('api.me', 'api.profiles.update', 'api.profiles.destroy', 'api.families.holder', 'api.families.invitations.store',
        'api.family-invitations.accept', 'api.caregiver-links.accept', 'api.caregiver-links.update', 'api.profiles.caregiver-links.store');

    $id = (string) Str::uuid7();
    foreach ($routes as $route) {
        // The width of a picture is a number: with an id there the address would be none, and no guard would be asked.
        $url = '/'.preg_replace(['/\{width\}/', '/\{[^}]+\}/'], ['320', $id], $route->uri());
        $answer = PeopleFixtures::api($route->methods()[0], $url, [], $headers);
        expect($answer->getStatusCode())->toBe(403, $route->methods()[0].' '.$url);
    }
});
