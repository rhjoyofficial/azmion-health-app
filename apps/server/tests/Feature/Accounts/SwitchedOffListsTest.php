<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\PeopleLists;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\ActingFor;
use Tests\Support\DeletionFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * A switched-off person in the pages of other people (plan-WP-08 decision 51): the member or caregiver row stays with the
 * name and `notInUse`, without a link and without a reason; everywhere else the person is not there.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
});

/** The row of this person on the family page of $viewer. @return array<string, mixed> */
function solMember(User $viewer, Person $person): array
{
    PeopleFixtures::web($viewer);
    [$component, $props] = PeopleFixtures::page('/app/family');
    expect(AccountsPagesContract::mismatches($component, $props))->toBe([]);

    return collect($props['groups'])->flatMap(fn (array $group): array => $group['members'])->firstWhere('personId', $person->id) ?? [];
}

it('keeps a switched-off dependant on the family page: the name, not in use, no link and no way to remove', function (): void {
    [$holder, , , $child] = RightsFixtures::family();
    $before = solMember($holder, $child);
    expect($before['notInUse'])->toBeFalse()->and($before['url'])->not->toBeNull()->and($before['removeUrl'])->not->toBeNull();

    DeletionFixtures::off($child, $holder);
    $row = solMember($holder, $child);

    expect($row['name'])->toBe('Tuni')
        ->and($row['notInUse'])->toBeTrue()
        ->and($row['url'])->toBeNull()
        ->and($row['removeUrl'])->toBeNull()
        ->and($row['consentNeeded'])->toBeFalse()->and($row['consentUrl'])->toBeNull()
        ->and((string) json_encode($row))->not->toContain('deletion')->not->toContain('switched');
});

it('keeps a switched-off adult on the family page: the holder may remove but not hand the family over', function (): void {
    [$holder, , $group] = RightsFixtures::family();
    [$salma, $salmaPerson] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult($group, $salmaPerson);
    PeopleFixtures::share($salmaPerson, $holder, ['profile']);
    expect(solMember($holder, $salmaPerson))->toMatchArray(['notInUse' => false, 'url' => "/app/people/{$salmaPerson->id}", 'makeHolderUrl' => "/app/family/{$group->id}/holder"]);

    DeletionFixtures::off($salmaPerson);
    $row = solMember($holder, $salmaPerson);

    expect($row)->toMatchArray(['name' => 'Salma Khatun', 'notInUse' => true, 'url' => null, 'makeHolderUrl' => null])
        ->and($row['removeUrl'])->toContain('/members/')
        ->and($salma->exists)->toBeTrue();
});

it('counts no switched-off adult among the ones who could keep the dependants, so the last one in use cannot leave', function (): void {
    [$holder, , $group] = RightsFixtures::family();
    [, $salmaPerson] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult($group, $salmaPerson);
    PeopleFixtures::web($holder);
    [, $props] = PeopleFixtures::page('/app/family');
    expect($props['groups'][0]['lastAdultWithDependants'])->toBeFalse()->and($props['groups'][0]['actions']['leave'])->not->toBeNull();

    DeletionFixtures::off($salmaPerson);
    [, $props] = PeopleFixtures::page('/app/family');
    expect($props['groups'][0]['lastAdultWithDependants'])->toBeTrue()->and($props['groups'][0]['actions']['leave'])->toBeNull();
});

it('says the same in the app: the member stays with `in_use` false', function (): void {
    [$holder, , , $child] = RightsFixtures::family();
    $member = fn (): array => collect(PeopleFixtures::api('get', '/api/v1/families/mine', headers: PeopleFixtures::app($holder))->assertOk()->json('data.0.members'))
        ->firstWhere('person_id', $child->id);
    expect($member()['in_use'])->toBeTrue();

    DeletionFixtures::off($child, $holder);
    expect($member()['in_use'])->toBeFalse()->and($member()['name'])->toBe('Tuni');
});

it('leaves a switched-off person out of the people a viewer answers for, may open or lists in the app', function (): void {
    [$holder, $holderPerson, , $child] = RightsFixtures::family();
    [, $cared] = PeopleFixtures::patient('Cared Person');
    $caregiver = ActingFor::asCaregiver($cared, ['bookings']);
    $lists = fn (): PeopleLists => app(PeopleLists::class);
    $listed = fn (User $user): array => array_column(PeopleFixtures::api('get', '/api/v1/profiles', headers: PeopleFixtures::app($user))->assertOk()->json('data'), 'id');
    expect($listed($holder))->toBe([$holderPerson->id, $child->id])
        ->and($listed($caregiver))->toContain($cared->id)
        ->and($lists()->openable($caregiver, [$cared->id]))->toBe([$cared->id]);

    DeletionFixtures::off($child, $holder);
    DeletionFixtures::off($cared);

    expect(array_column($lists()->managed($holder, 50), 'personId'))->toBe([$holderPerson->id])
        ->and($lists()->openable($holder, [$holderPerson->id, $child->id]))->toBe([$holderPerson->id])
        ->and($lists()->openable($caregiver, [$cared->id]))->toBe([])
        ->and($listed($holder))->toBe([$holderPerson->id])
        ->and($listed($caregiver))->not->toContain($cared->id);
});

it('shows a caregiver a switched-off person by name with the end action only, and ending works', function (): void {
    [, $cared] = PeopleFixtures::patient('Cared Person');
    $caregiver = ActingFor::asCaregiver($cared, ['bookings', 'prescriptions']);
    $link = CaregiverLink::query()->where('caregiver_user_id', $caregiver->id)->sole();
    DeletionFixtures::off($cared);
    PeopleFixtures::web($caregiver);

    [$component, $props] = PeopleFixtures::page('/app/caregivers');

    expect(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['caringFor'])->toBe([])
        ->and($props['formerCaringFor'])->toBe([])
        ->and($props['notInUseCaringFor'])->toBe([['linkId' => $link->id, 'name' => 'Cared Person', 'removeUrl' => "/app/caregiver-links/{$link->id}"]])
        ->and((string) json_encode($props))->not->toContain($cared->id)->not->toContain('prescriptions');

    PeopleFixtures::form('delete', $props['notInUseCaringFor'][0]['removeUrl'], [], '/app/caregivers')->assertStatus(303)->assertSessionHasNoErrors();
    expect($link->refresh()->status)->toBe('revoked');
});

it('marks a switched-off caregiver of the viewer, whose link the viewer still ends', function (): void {
    [$user, $person] = PeopleFixtures::patient('Karim Ali');
    $caregiver = ActingFor::asCaregiver($person, ['bookings']);
    PeopleFixtures::web($user);
    expect(PeopleFixtures::page('/app/caregivers')[1]['given'][0]['notInUse'])->toBeFalse();

    DeletionFixtures::off(Person::query()->where('user_id', $caregiver->id)->sole());
    [$component, $props] = PeopleFixtures::page('/app/caregivers');

    expect(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['given'][0]['notInUse'])->toBeTrue()
        ->and($props['given'][0]['caregiverName'])->not->toBe('')
        ->and($props['given'][0]['removeUrl'])->not->toBeNull();

    // Access can always be taken back, also while the other side is off: it must not wake up with the account.
    $link = CaregiverLink::query()->where('caregiver_user_id', $caregiver->id)->sole();
    $open = fn (): int => AccessGrant::query()->where('caregiver_link_id', $link->id)->whereNull('revoked_at')->count();
    expect($open())->toBeGreaterThan(0);
    PeopleFixtures::form('delete', $props['given'][0]['removeUrl'], [], '/app/caregivers')->assertStatus(303)->assertRedirect('/app/caregivers')->assertSessionHasNoErrors();
    expect($link->refresh()->only(['status', 'ended_by']))->toBe(['status' => 'revoked', 'ended_by' => $user->id])
        ->and($open())->toBe(0)
        ->and(PeopleFixtures::page('/app/caregivers')[1]['given'])->toBe([]);
});

it('names a switched-off caregiver and a switched-off adult on the sharing page: not in use now', function (): void {
    [$user, $person] = PeopleFixtures::patient('Karim Ali');
    [$salma, $salmaPerson] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult(PeopleFixtures::group($person), $salmaPerson, manages: false);
    $caregiver = ActingFor::asCaregiver($person, ['bookings']);
    DB::table('persons')->where('user_id', $caregiver->id)->update(['display_name' => 'Nasrin Akter']);
    PrivacyRule::factory()->create(['person_id' => $person->id, 'item_type' => 'prescription', 'hidden_from_user_id' => $salma->id]);

    DeletionFixtures::off(Person::query()->where('user_id', $caregiver->id)->sole());
    DeletionFixtures::off($salmaPerson);
    PeopleFixtures::web($user);
    [$component, $props] = PeopleFixtures::page("/app/people/{$person->id}/sharing");
    $api = PeopleFixtures::api('GET', "/api/v1/profiles/{$person->id}/sharing", headers: PeopleFixtures::app($user))->assertOk();

    expect(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['caregivers'][0]['name'])->toBe('Nasrin Akter')
        ->and($props['caregivers'][0]['notInUse'])->toBeTrue()
        // Nothing to change for now, so the row leads to the list, where the link can be removed.
        ->and($props['caregivers'][0]['url'])->toBe('/app/caregivers')
        ->and($props['hidden'][0]['hiddenFrom'])->toBe(['id' => $salma->id, 'name' => 'Salma Khatun'])
        // Salma holds no share, so nothing is offered to her.
        ->and($props['grantees'])->toBe([])
        ->and($api->json('caregivers.0.name'))->toBe('Nasrin Akter')
        ->and($api->json('caregivers.0.in_use'))->toBeFalse();
});

it('does not offer the invitation to care for somebody who is switched off, and offers it again after', function (): void {
    [$holder, , , $child] = RightsFixtures::family();
    [$invitee] = PeopleFixtures::patient('Nasrin Akter');
    $row = AccountInvitation::factory()->create([
        'kind' => 'caregiver', 'invited_by' => $holder->id, 'person_id' => $child->id, 'family_group_id' => null, 'phone_hash' => $invitee->phone_hash,
        'phone_last3' => substr((string) $invitee->phone_enc, -3), 'scopes' => ['bookings'], 'expires_at' => CarbonImmutable::now()->addDays(3),
    ]);
    PeopleFixtures::web($invitee);
    $shown = fn (): array => array_column(PeopleFixtures::page('/app/invitations')[1]['invitations'], 'invitationId');
    expect($shown())->toBe([$row->id]);

    $request = DeletionFixtures::off($child, $holder);
    expect($shown())->toBe([]);

    DB::table('data_rights_requests')->where('id', $request->id)->update(['status' => 'cancelled']);
    expect($shown())->toBe([$row->id]);
});

it('treats a switched-off adult as no member of the family in every family question', function (): void {
    [$holder, , $group] = RightsFixtures::family();
    [$salma, $salmaPerson] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult($group, $salmaPerson);
    // The database keeps one adult in use beside the child (003090): Rafiq, who manages nobody.
    PeopleFixtures::adult($group, PeopleFixtures::patient('Rafiq Ali')[1], manages: false);
    $families = app(Families::class);
    expect($families->adult($salma, $group->id))->toBeInstanceOf(FamilyMember::class)
        ->and($families->mayInviteAdults($holder, $group->id))->toBeTrue();

    DeletionFixtures::off($salmaPerson);
    DeletionFixtures::off(Person::query()->where('user_id', $holder->id)->sole());

    // Asked with the models from before the switch: the answer comes from the rows, not from the status they carry.
    expect(fn () => app(Families::class)->adult($salma, $group->id))->toThrow(NotFoundHttpException::class)
        ->and(fn () => app(Families::class)->ownPerson($salma))->toThrow(NotFoundHttpException::class)
        ->and(app(Families::class)->mayInviteAdults($holder, $group->id))->toBeFalse()
        ->and(app(Families::class)->otherManagers($group->id, $holder))->toBe([]);
});
