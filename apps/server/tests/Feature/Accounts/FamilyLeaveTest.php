<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 16 (G-01, G12): an adult leaves by themself, the holder removes an adult. Access to the dependants
 * and every family share between the two sides end in the same request. The last adult of a family with dependants stays;
 * a holder with other adults hands the family over first; a holder left alone dissolves the group by leaving it.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** A holder, a second adult and a child in one family. @return array{0: FamilyGroup, 1: User, 2: Person, 3: User, 4: Person, 5: FamilyMember, 6: Person} */
function flvFamily(): array
{
    [$holder, $karim] = PeopleFixtures::patient('Karim Ali');
    [$adult, $salma] = PeopleFixtures::patient('Salma');
    $group = PeopleFixtures::group($karim);
    $member = PeopleFixtures::adult($group, $salma);
    $child = PeopleFixtures::dependant($group);

    return [$group, $holder, $karim, $adult, $salma, $member, $child];
}

function flvUrl(FamilyGroup $group, FamilyMember $member): string
{
    return "/app/family/{$group->id}/members/{$member->id}";
}

function flvRow(FamilyGroup $group, Person $person): FamilyMember
{
    return FamilyMember::query()->where('family_group_id', $group->id)->where('person_id', $person->id)->sole();
}

function flvHoldsFad(User $user): bool
{
    return DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_roles.user_id', $user->id)
        ->whereNull('user_roles.revoked_at')->where('roles.code', 'FAD')->exists();
}

function flvLiveGrants(Person $person, User $to): int
{
    return AccessGrant::query()->where('person_id', $person->id)->where('grantee_id', $to->id)->whereNull('revoked_at')->count();
}

it('lets an adult leave: the row ends, the role goes, the holder is told, the dependant closes at once', function (): void {
    [$group, $holder, , $adult, $salma, $member, $child] = flvFamily();
    PeopleFixtures::web($adult);
    PeopleFixtures::visit("/app/people/{$child->id}")->assertOk();

    PeopleFixtures::form('delete', flvUrl($group, $member), [], '/app/family')->assertStatus(303)->assertRedirect('/app/family')->assertSessionHasNoErrors();

    expect($member->refresh()->left_at)->not->toBeNull()
        ->and(flvHoldsFad($adult))->toBeFalse()->and(flvHoldsFad($holder))->toBeTrue();
    $audit = AccessFixtures::audits('family_member.left');
    expect($audit)->toHaveCount(1);
    $notice = PeopleFixtures::notice('accounts.family_member_left');
    expect($notice->user_id)->toBe($holder->id)->and($notice->body_enc)->toContain('Salma');
    PeopleFixtures::visit("/app/people/{$child->id}")->assertNotFound();
    PeopleFixtures::visit("/app/people/{$salma->id}")->assertOk();
});

it('lets the holder remove an adult, who is told', function (): void {
    [$group, $holder, , $adult, , $member, $child] = flvFamily();
    PeopleFixtures::web($holder);

    PeopleFixtures::form('delete', flvUrl($group, $member), [], '/app/family')->assertStatus(303)->assertRedirect('/app/family')->assertSessionHasNoErrors();

    expect($member->refresh()->left_at)->not->toBeNull()->and(flvHoldsFad($adult))->toBeFalse()
        ->and(AccessFixtures::audits('family_member.removed'))->toHaveCount(1);
    $notice = PeopleFixtures::notice('accounts.family_member_removed');
    expect($notice->user_id)->toBe($adult->id)->and($notice->body_enc)->toContain($group->name);
    PeopleFixtures::web($adult);
    PeopleFixtures::visit("/app/people/{$child->id}")->assertNotFound();
});

it('lets nobody else end a membership', function (string $who): void {
    [$group, , $karim, $adult, , $member] = flvFamily();
    [$third, $other] = PeopleFixtures::patient('Third');
    if ($who === 'another adult') {
        PeopleFixtures::adult($group, $other);
    }
    if ($who === 'the holder of another family') {
        PeopleFixtures::group($other);
    }
    PeopleFixtures::web($third);
    PeopleFixtures::form('delete', flvUrl($group, $member))->assertStatus(303)->assertSessionHasErrors('form');
    // An adult cannot remove the holder either.
    PeopleFixtures::web($adult);
    PeopleFixtures::form('delete', flvUrl($group, flvRow($group, $karim)))->assertStatus(303)->assertSessionHasErrors('form');

    expect(FamilyMember::query()->where('family_group_id', $group->id)->whereNotNull('left_at')->count())->toBe(0);
})->with(['another adult', 'the holder of another family', 'a stranger']);

it('finds the member only through its own live group row', function (): void {
    [$group, $holder, , , , $member, $child] = flvFamily();
    [, $other] = PeopleFixtures::patient('Other');
    $elsewhere = PeopleFixtures::group($other);
    PeopleFixtures::web($holder);

    PeopleFixtures::form('delete', "/app/family/{$group->id}/members/".flvRow($elsewhere, $other)->id)->assertStatus(303)->assertSessionHasErrors('form');
    PeopleFixtures::form('delete', "/app/family/{$elsewhere->id}/members/{$member->id}")->assertStatus(303)->assertSessionHasErrors('form');
    // A dependant has a route of their own, with its own checks (decision 13).
    PeopleFixtures::form('delete', flvUrl($group, flvRow($group, $child)))->assertStatus(303)->assertSessionHasErrors('form');
    PeopleFixtures::form('delete', flvUrl($group, $member))->assertStatus(303);
    PeopleFixtures::form('delete', flvUrl($group, $member))->assertStatus(303)->assertSessionHasErrors('form');

    expect(AccessFixtures::audits('family_member.removed'))->toHaveCount(1);
});

it('keeps the last adult of a family with dependants', function (): void {
    [$holder, $karim] = PeopleFixtures::patient('Karim Ali');
    $group = PeopleFixtures::group($karim);
    PeopleFixtures::dependant($group);
    PeopleFixtures::web($holder);

    $answer = PeopleFixtures::form('delete', flvUrl($group, flvRow($group, $karim)));

    expect(PeopleFixtures::errors($answer))->toBe(['form' => __('accounts_errors.last_adult_with_dependants')])
        ->and(flvRow($group, $karim)->left_at)->toBeNull();
});

it('asks a holder with other adults to hand the family over first', function (): void {
    [$group, $holder, $karim] = flvFamily();
    PeopleFixtures::web($holder);

    $answer = PeopleFixtures::form('delete', flvUrl($group, flvRow($group, $karim)));

    expect(PeopleFixtures::errors($answer))->toBe(['form' => __('accounts_errors.holder_must_transfer')])
        ->and(flvRow($group, $karim)->left_at)->toBeNull();
});

it('dissolves the group when its holder leaves alone: kept as history, its invitations cancelled, a new one possible', function (): void {
    [$holder, $karim] = PeopleFixtures::patient('Karim Ali');
    $group = PeopleFixtures::group($karim);
    $row = flvRow($group, $karim);
    $waiting = AccountInvitation::factory()->create(['family_group_id' => $group->id, 'invited_by' => $holder->id]);
    PeopleFixtures::web($holder);

    PeopleFixtures::form('delete', flvUrl($group, $row), [], '/app/family')->assertStatus(303)->assertSessionHasNoErrors();

    expect($row->refresh()->left_at)->not->toBeNull()
        ->and($group->refresh()->holder_member_id)->toBe($row->id)
        ->and($waiting->refresh()->status)->toBe('cancelled')
        ->and(DB::table('notifications')->where('template_key', 'accounts.family_member_left')->count())->toBe(0);
    [, $props] = PeopleFixtures::page('/app/family');
    expect($props['groups'])->toBe([]);
    PeopleFixtures::form('post', '/app/family', ['name' => 'New'], '/app/family')->assertSessionHasNoErrors();
    expect(FamilyGroup::query()->count())->toBe(2);
});

it('revokes the family shares between the leaver and the group, both ways, and nothing else', function (string $how): void {
    [$group, $holder, $karim, $adult, $salma, $member, $child] = flvFamily();
    [$doctorish] = PeopleFixtures::patient('Outside');
    PeopleFixtures::share($karim, $adult, ['profile', 'bookings']);
    PeopleFixtures::share($child, $adult, ['vault_all']);
    PeopleFixtures::share($salma, $holder, ['profile']);
    // Not of this group, and not a family share: both stay.
    PeopleFixtures::share($salma, $doctorish, ['profile']);
    $link = CaregiverLink::factory()->create(['person_id' => $karim->id, 'caregiver_user_id' => $adult->id, 'status' => 'active', 'accepted_at' => now(), 'invited_by' => $holder->id]);
    AccessGrant::factory()->create([
        'person_id' => $karim->id, 'grantee_type' => 'user', 'grantee_id' => $adult->id, 'scope' => 'profile', 'source' => 'caregiver_link',
        'caregiver_link_id' => $link->id, 'valid_from' => now()->subHour(), 'granted_by' => $holder->id,
    ]);
    PeopleFixtures::web($how === 'leave' ? $adult : $holder);

    PeopleFixtures::form('delete', flvUrl($group, $member))->assertStatus(303)->assertSessionHasNoErrors();

    expect(AccessGrant::query()->where('source', 'family_share')->where('grantee_id', $adult->id)->whereNull('revoked_at')->count())->toBe(0)
        ->and(flvLiveGrants($salma, $holder))->toBe(0)
        ->and(flvLiveGrants($salma, $doctorish))->toBe(1)
        ->and(AccessGrant::query()->where('source', 'caregiver_link')->whereNull('revoked_at')->count())->toBe(1)
        ->and(AccessFixtures::audits('access_grant.revoked'))->toHaveCount(4);
})->with(['leave', 'remove']);

it('keeps the shares of two adults who still share another family, but not those on the dependants of this one', function (): void {
    [$group, $holder, $karim, $adult, $salma, $member, $child] = flvFamily();
    $second = PeopleFixtures::group($salma);
    PeopleFixtures::adult($second, $karim);
    PeopleFixtures::share($karim, $adult, ['profile']);
    PeopleFixtures::share($salma, $holder, ['profile']);
    PeopleFixtures::share($child, $adult, ['vault_all']);
    PeopleFixtures::web($adult);

    PeopleFixtures::form('delete', flvUrl($group, $member))->assertStatus(303)->assertSessionHasNoErrors();

    expect(flvLiveGrants($karim, $adult))->toBe(1)->and(flvLiveGrants($salma, $holder))->toBe(1)->and(flvLiveGrants($child, $adult))->toBe(0)
        ->and(flvHoldsFad($adult))->toBeTrue();
});

it('leaves and removes from the app', function (): void {
    [$group, $holder, $karim, $adult, , $member] = flvFamily();
    $url = "/api/v1/families/{$group->id}/members/";

    PeopleFixtures::api('DELETE', $url.flvRow($group, $karim)->id, [], PeopleFixtures::app($holder))->assertConflict()->assertJsonPath('code', 'holder_must_transfer');
    PeopleFixtures::api('DELETE', $url.$member->id, [], PeopleFixtures::app($adult))->assertNoContent();

    expect($member->refresh()->left_at)->not->toBeNull();
    PeopleFixtures::api('DELETE', $url.$member->id, [], PeopleFixtures::app($holder))->assertNotFound();
});
