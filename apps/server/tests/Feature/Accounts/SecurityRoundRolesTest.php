<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\AccessFixtures;
use Tests\Support\ActingFor;
use Tests\Support\PeopleFixtures;

/*
 * Security review RW8A-SEC, L1 and M3: which role the audit row of a family or caregiver write names, and that every
 * route which acts for another person asks `accounts.acting_for.use` (plan-WP-08 decisions 4 and 19).
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** A holder with a dependant who is also the caregiver of someone outside the family. @return array{0: User, 1: FamilyGroup, 2: Person} */
function srrHolderAndCaregiver(): array
{
    [, $aunt] = PeopleFixtures::patient('Old Aunt');
    $user = ActingFor::asCaregiver($aunt, ['bookings']);
    $person = Person::query()->where('user_id', $user->id)->sole();
    $group = PeopleFixtures::group($person);

    return [$user, $group, PeopleFixtures::dependant($group)];
}

/** The role on the only audit row of an action. */
function srrRole(string $action): ?string
{
    $rows = AccessFixtures::audits($action);
    expect($rows)->toHaveCount(1);

    return $rows[0]->actor_role;
}

it('names FAD on a family write of a holder who is also a caregiver', function (string $side): void {
    [$user, $group, $child] = srrHolderAndCaregiver();
    $invite = ['phone' => '01711000321', 'confirmed' => true, 'relationship' => 'spouse'];

    if ($side === 'web') {
        PeopleFixtures::web($user, stepUp: true);
        PeopleFixtures::form('post', "/app/family/{$group->id}/invitations", $invite)->assertSessionHasNoErrors();
        PeopleFixtures::form('delete', "/app/family/{$group->id}/dependants/{$child->id}")->assertSessionHasNoErrors();
    } else {
        $headers = PeopleFixtures::app($user, stepUp: true);
        PeopleFixtures::api('POST', "/api/v1/families/{$group->id}/invitations", $invite, $headers)->assertCreated();
        PeopleFixtures::api('DELETE', "/api/v1/profiles/{$child->id}", [], $headers)->assertNoContent();
    }

    expect(DB::table('user_roles')->where('user_id', $user->id)->whereNull('revoked_at')->count())->toBeGreaterThanOrEqual(2)
        ->and(srrRole('invitation.created'))->toBe('FAD')
        ->and(srrRole('dependant.removed'))->toBe('FAD');
})->with(['web', 'app']);

/** A holder, their dependant with a caregiver, and the link. @return array{0: User, 1: FamilyGroup, 2: Person, 3: User, 4: CaregiverLink} */
function srrCaredFor(): array
{
    [$user, $holder] = PeopleFixtures::patient('Karim Ali');
    $group = PeopleFixtures::group($holder);
    $child = PeopleFixtures::dependant($group);
    $caregiver = ActingFor::asCaregiver($child, ['bookings']);

    return [$user, $group, $child, $caregiver, CaregiverLink::query()->where('person_id', $child->id)->sole()];
}

/** Takes every acting role from $user, as an admin who revokes it would. */
function srrNoActing(User $user): void
{
    DB::table('user_roles')->where('user_id', $user->id)
        ->whereIn('role_id', DB::table('roles')->whereIn('code', ['FAD', 'CG'])->pluck('id'))->update(['revoked_at' => CarbonImmutable::now()]);
}

function srrInvite(): array
{
    return ['phone' => '01711000321', 'confirmed' => true, 'scopes' => ['bookings'], 'end_preset_days' => 30, 'versions' => ['caregiver_link' => 1]];
}

it('refuses every acting-for write to a manager without accounts.acting_for.use, web and API', function (string $side, string $method, string $path, array $data): void {
    [$user, $group, $child, , $link] = srrCaredFor();
    $url = str_replace(['{group}', '{child}', '{link}'], [$group->id, $child->id, $link->id], $path);
    $call = function () use ($side, $method, $url, $data, $user) {
        if ($side === 'api') {
            return PeopleFixtures::api($method, $url, $data, PeopleFixtures::app($user, stepUp: true));
        }
        PeopleFixtures::web($user, stepUp: true);

        return $method === 'GET' ? PeopleFixtures::visit($url) : PeopleFixtures::form(strtolower($method), $url, $data);
    };
    srrNoActing($user);

    $call()->assertNotFound();

    expect($child->refresh()->deleted_at)->toBeNull()
        ->and($link->refresh()->status)->toBe('active')
        ->and(AccountInvitation::query()->count())->toBe(0)
        ->and(DB::table('access_grants')->where('caregiver_link_id', $link->id)->whereNull('revoked_at')->count())->toBe(2);

    // The permission is the only thing that was missing.
    PeopleFixtures::sync(Person::query()->where('user_id', $user->id)->sole());
    expect($call()->getStatusCode())->toBeIn([200, 201, 204, 303]);
})->with([
    'API invite a caregiver' => ['api', 'POST', '/api/v1/profiles/{child}/caregiver-links', srrInvite()],
    'API change a link' => ['api', 'PATCH', '/api/v1/caregiver-links/{link}', ['scopes' => ['bookings', 'payments']]],
    'API end a link' => ['api', 'DELETE', '/api/v1/caregiver-links/{link}', []],
    'web open a link' => ['web', 'GET', '/app/caregiver-links/{link}', []],
    'web change a link' => ['web', 'PUT', '/app/caregiver-links/{link}', ['scopes' => ['bookings', 'payments'], 'end_preset_days' => null]],
    'web end a link' => ['web', 'DELETE', '/app/caregiver-links/{link}', []],
    'web remove a dependant' => ['web', 'DELETE', '/app/family/{group}/dependants/{child}', []],
]);

it('lets a caregiver end their own link without the permission, and names CG', function (string $side): void {
    [, , $child, $caregiver, $link] = srrCaredFor();
    srrNoActing($caregiver);

    if ($side === 'web') {
        PeopleFixtures::web($caregiver);
        PeopleFixtures::form('delete', "/app/caregiver-links/{$link->id}")->assertStatus(303);
    } else {
        PeopleFixtures::api('DELETE', "/api/v1/caregiver-links/{$link->id}", [], PeopleFixtures::app($caregiver))->assertNoContent();
    }

    expect($link->refresh()->status)->toBe('revoked')->and(srrRole('caregiver_link.ended'))->toBe('CG');
    ActingFor::assertAuditedActingFor($child->id, 'caregiver_link.ended');
})->with(['web', 'app']);

it('names the role of the managing side on a changed and an ended link', function (string $side, string $whose): void {
    [$user, $holder] = PeopleFixtures::patient('Karim Ali');
    $person = $whose === 'own' ? $holder : PeopleFixtures::dependant(PeopleFixtures::group($holder));
    ActingFor::asCaregiver($person, ['bookings', 'payments']);
    $link = CaregiverLink::query()->sole();
    $data = ['scopes' => ['bookings'], 'end_preset_days' => null];

    if ($side === 'web') {
        PeopleFixtures::web($user);
        PeopleFixtures::form('put', "/app/caregiver-links/{$link->id}", $data)->assertSessionHasNoErrors();
        PeopleFixtures::form('delete', "/app/caregiver-links/{$link->id}")->assertStatus(303);
    } else {
        $headers = PeopleFixtures::app($user);
        PeopleFixtures::api('PATCH', "/api/v1/caregiver-links/{$link->id}", $data, $headers)->assertOk();
        PeopleFixtures::api('DELETE', "/api/v1/caregiver-links/{$link->id}", [], $headers)->assertNoContent();
    }

    $role = $whose === 'own' ? 'PAT' : 'FAD';
    expect([srrRole('caregiver_link.changed'), srrRole('caregiver_link.ended')])->toBe([$role, $role])
        ->and(AccessFixtures::audits('caregiver_link.ended')[0]->acting_for_person_id)->toBe($whose === 'own' ? null : $person->id);
})->with(['web', 'app'])->with(['own', 'managed']);

it('invites a caregiver from the app with the person in the path, the own person included (W8A-23)', function (): void {
    [$user, $holder] = PeopleFixtures::patient('Karim Ali');
    $child = PeopleFixtures::dependant(PeopleFixtures::group($holder));
    [, $stranger] = PeopleFixtures::patient('Stranger');
    $headers = PeopleFixtures::app($user, stepUp: true);

    foreach ([$holder, $child] as $person) {
        PeopleFixtures::api('POST', "/api/v1/profiles/{$person->id}/caregiver-links", srrInvite(), $headers)->assertCreated();
    }
    // A person in the body is not read; one in the path that is no uuid, or no person of the caller, is a 404.
    PeopleFixtures::api('POST', "/api/v1/profiles/{$stranger->id}/caregiver-links", ['person_id' => $holder->id, ...srrInvite()], $headers)->assertNotFound();
    PeopleFixtures::api('POST', '/api/v1/profiles/none/caregiver-links', srrInvite(), $headers)->assertNotFound();

    expect(AccountInvitation::query()->orderBy('created_at')->orderBy('id')->pluck('person_id')->all())->toBe([$holder->id, $child->id])
        ->and(array_column(AccessFixtures::audits('invitation.created'), 'actor_role'))->toBe(['PAT', 'FAD'])
        ->and(collect(Route::getRoutes()->getRoutes())->filter(fn ($route): bool => $route->uri() === 'api/v1/caregiver-links')->count())->toBe(0);
});

it('lets a caregiver end a link of a removed dependant', function (string $side): void {
    [$user, $group, $child, $caregiver, $link] = srrCaredFor();
    PeopleFixtures::web($user, stepUp: true);
    PeopleFixtures::form('delete', "/app/family/{$group->id}/dependants/{$child->id}")->assertSessionHasNoErrors();

    // The managing side has nothing on a removed person but the restore.
    PeopleFixtures::form('delete', "/app/caregiver-links/{$link->id}")->assertNotFound();
    if ($side === 'web') {
        PeopleFixtures::web($caregiver);
        PeopleFixtures::form('delete', "/app/caregiver-links/{$link->id}")->assertStatus(303);
    } else {
        PeopleFixtures::api('DELETE', "/api/v1/caregiver-links/{$link->id}", [], PeopleFixtures::app($caregiver))->assertNoContent();
    }

    expect($link->refresh()->only(['status', 'ended_by']))->toBe(['status' => 'revoked', 'ended_by' => $caregiver->id])
        ->and(DB::table('access_grants')->where('caregiver_link_id', $link->id)->whereNull('revoked_at')->count())->toBe(0)
        ->and(DB::table('consent_records')->where('person_id', $child->id)->where('target_id', $link->id)->value('action'))->toBe('withdrawn');
    ActingFor::assertAuditedActingFor($child->id, 'caregiver_link.ended');

    // A restore does not bring it back.
    PeopleFixtures::web($user);
    PeopleFixtures::form('post', "/app/family/{$group->id}/dependants/{$child->id}/restore")->assertSessionHasNoErrors();
    PeopleFixtures::web($caregiver);
    PeopleFixtures::visit("/app/people/{$child->id}")->assertNotFound();
})->with(['web', 'app']);
