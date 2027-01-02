<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Auth\Contracts\PickedPerson;
use App\Models\User;
use App\Modules\Accounts\Actions\Access\GrantAccess;
use App\Modules\Accounts\Actions\Support\SyncPatientSideRoles;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountPermissions;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Foundation\Support\PermissionKeys;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Tests\Support\AccessFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 2 (review RW8S3, R2; the lead's join of step 4): the person the patient website shows as picked.
 * The session keeps an id for the picker and the bar only; the server never decides access by it. The one shared prop
 * `pickedPerson` is read again at every request with PersonAccess::basis() under Scope::Profile, for a family manager and
 * a caregiver only, so a caregiver whose link ended stops seeing the name on the next page. The picker of the home page
 * lists the same people as GET /profiles, with "consent needed" for a dependant whose consent is due (decision 50).
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** Karim, who manages Tuni and is caregiver of Rahima. @return array{0: User, 1: Person, 2: Person, 3: Person} the user, own person, dependant, cared for */
function pickWorld(): array
{
    [$user, $karim] = PeopleFixtures::patient('Karim Ali');
    $child = PeopleFixtures::dependant(PeopleFixtures::group($karim), 'Tuni');
    [, $rahima] = PeopleFixtures::patient('Rahima Begum');
    $link = CaregiverLink::factory()->active()->create([
        'person_id' => $rahima->id, 'caregiver_user_id' => $user->id, 'invited_by' => $rahima->user_id, 'accepted_at' => CarbonImmutable::now(),
    ]);
    foreach (['profile', 'bookings'] as $scope) {
        app(GrantAccess::class)->handle(User::query()->findOrFail($rahima->user_id), $rahima->id, 'caregiver_link', 'user', $user->id, Scope::from($scope), $link->id);
    }
    app(SyncPatientSideRoles::class)->handle($user);

    return [$user->refresh(), $karim, $child, $rahima];
}

/** The shared prop on a page of the patient website. */
function pickShown(string $url = '/app/family'): mixed
{
    $page = json_decode((string) json_encode(PeopleFixtures::visit($url)->assertOk()->viewData('page')), true);
    expect($page['props'])->toHaveKey('pickedPerson');

    return $page['props']['pickedPerson'];
}

function pick(Person $person): void
{
    PeopleFixtures::form('post', "/app/people/{$person->id}/pick", [], '/app')->assertStatus(303)->assertRedirect('/app')->assertSessionHasNoErrors();
}

it('shows nobody until somebody is picked, then the picked one on every page, and nobody again after a pick of oneself', function (): void {
    [$user, $karim, $child, $rahima] = pickWorld();
    PeopleFixtures::web($user);
    $back = "/app/people/{$karim->id}/pick";
    expect(pickShown())->toBeNull();

    pick($child);
    expect(pickShown())->toBe(['personId' => $child->id, 'name' => 'Tuni', 'backUrl' => $back, 'mayReadVault' => true])
        ->and(pickShown('/app/caregivers'))->toBe(['personId' => $child->id, 'name' => 'Tuni', 'backUrl' => $back, 'mayReadVault' => true]);

    pick($rahima);
    expect(pickShown())->toBe(['personId' => $rahima->id, 'name' => 'Rahima Begum', 'backUrl' => $back, 'mayReadVault' => false]);

    pick($karim);
    expect(pickShown())->toBeNull();
});

it('forgets the name on the next page when the caregiver link ended, or the dependant left the family', function (string $case): void {
    [$user, , $child, $rahima] = pickWorld();
    PeopleFixtures::web($user);
    pick($case === 'link' ? $rahima : $child);
    expect(pickShown())->not->toBeNull();

    if ($case === 'link') {
        CaregiverLink::query()->where('person_id', $rahima->id)->update(['status' => 'revoked', 'revoked_at' => CarbonImmutable::now(), 'ended_by' => $user->id]);
    } else {
        FamilyMember::query()->where('person_id', $child->id)->update(['left_at' => CarbonImmutable::now()]);
    }

    expect(pickShown())->toBeNull();
})->with(['link', 'family']);

it('refuses to pick a person the viewer has no part in, or who only shares with them, and keeps the pick there was', function (string $case): void {
    [$user, , $child] = pickWorld();
    [, $other] = PeopleFixtures::patient('Salma Ali');
    if ($case === 'shares') {
        PeopleFixtures::adult(PeopleFixtures::group($other), Person::query()->where('user_id', $user->id)->sole());
        PeopleFixtures::share($other, $user, ['profile']);
    }
    PeopleFixtures::web($user);
    pick($child);

    PeopleFixtures::form('post', "/app/people/{$other->id}/pick", [], '/app')->assertNotFound();

    expect(pickShown()['personId'])->toBe($child->id);
})->with(['a stranger', 'shares']);

it('gives nothing by a pick: a page of another person is opened by the rules, not by the session', function (): void {
    [$user, $karim, , $rahima] = pickWorld();
    PeopleFixtures::web($user);
    pick($rahima);

    // Caregiver with bookings alone: the consents of the picked person stay closed.
    PeopleFixtures::visit("/app/people/{$rahima->id}/consents")->assertNotFound();
    // Reading the prop marks no request as acting for the picked person.
    PeopleFixtures::form('put', "/app/people/{$karim->id}/profile", ['name' => 'Karim Uddin', 'version' => PeopleFixtures::version($karim)])->assertSessionHasNoErrors();
    expect(AccessFixtures::audits('person.updated'))->toHaveCount(1)
        ->and(AccessFixtures::audits('person.updated')[0]->acting_for_person_id)->toBeNull();
});

it('stands behind the re-consent gate, the own permission, the limiter and the scope', function (): void {
    $route = Route::getRoutes()->getByName('app.people.pick');

    expect($route?->uri())->toBe('app/people/{person}/pick')->and($route?->methods())->toBe(['POST'])
        ->and($route?->gatherMiddleware())->toContain('auth', 'surface:app', 'consent-current', 'can:accounts.profile.edit_own', 'throttle:api', 'person:profile');
});

it('gives the home page the people to pick from: me first, then by name, with the consent that is due', function (): void {
    [$user, $karim, $child, $rahima] = pickWorld();
    PeopleFixtures::web($user);
    $row = fn (Person $person, string $kind, ?string $relationship, bool $due): array => [
        'personId' => $person->id, 'name' => $person->display_name, 'kind' => $kind, 'relationship' => $relationship, 'consentNeeded' => $due,
        'consentUrl' => $due ? "/app/people/{$person->id}/consents/renew" : null, 'pickUrl' => "/app/people/{$person->id}/pick",
    ];
    $home = fn (): array => json_decode((string) json_encode(PeopleFixtures::visit('/app')->assertOk()->viewData('page')), true)['props']['picker'];

    expect($home())->toBe([
        'people' => [$row($karim, 'self', null, false), $row($rahima, 'cared_for', null, false), $row($child, 'dependant', 'daughter', true)],
        'currentId' => $karim->id,
        'addUrl' => '/app/family',
    ]);

    FlowsFixtures::consent($user, $child->id);
    pick($child);
    expect($home()['currentId'])->toBe($child->id)
        // The family of whoever looks: no way there while the pages are about somebody else (finding 55).
        ->and($home()['addUrl'])->toBeNull()
        ->and($home()['people'][2])->toBe($row($child, 'dependant', 'daughter', false));
});

// `profile` comes with every link, but a returned number takes back what the wrong holder granted (GrantsSinceMove): a scope
// another manager added afterwards may then stand alone.
it('offers nobody whose pick would be refused: a person cared for without the profile scope', function (): void {
    [$user, $karim, $child, $rahima] = pickWorld();
    AccessGrant::query()->where('person_id', $rahima->id)->where('scope', 'profile')->update(['revoked_at' => CarbonImmutable::now()]);
    PeopleFixtures::web($user);

    $picker = json_decode((string) json_encode(PeopleFixtures::visit('/app')->assertOk()->viewData('page')), true)['props']['picker'];

    expect(array_column($picker['people'], 'personId'))->toBe([$karim->id, $child->id]);
    PeopleFixtures::form('post', "/app/people/{$rahima->id}/pick", [], '/app')->assertNotFound();
});

it('answers nothing where there is no patient website: a guest, the API, a staff page', function (): void {
    [$user, , $child] = pickWorld();
    PeopleFixtures::web($user);
    pick($child);
    // Each request is a process of its own on the server; here the shared props of the visit before must go first.
    Inertia::flushShared();
    expect(json_decode((string) json_encode(PeopleFixtures::visit('/en')->assertOk()->viewData('page')), true)['props'])->not->toHaveKey('pickedPerson');

    app('auth')->forgetGuards();
    $this->flushSession();
    expect(json_decode((string) json_encode(PeopleFixtures::visit('/app/sign-in')->assertOk()->viewData('page')), true)['props']['pickedPerson'])->toBeNull()
        ->and(app()->bound(PickedPerson::class))->toBeTrue();
});

// A login that is only a caregiver has no right to the family page: pressed, the line did nothing at all (finding 55).
it('offers no new member to a login that may not open the family page', function (): void {
    [$user] = pickWorld();
    PeopleFixtures::web($user);
    app()->bind(PermissionLookup::class, fn (): PermissionLookup => new class implements PermissionLookup
    {
        public function permissionsFor(User $user): array
        {
            return array_values(array_diff(PermissionKeys::all(), [AccountPermissions::FAMILY]));
        }
    });

    expect(PeopleFixtures::page('/app')[1]['picker']['addUrl'])->toBeNull();
    PeopleFixtures::visit('/app/family')->assertForbidden();
});
