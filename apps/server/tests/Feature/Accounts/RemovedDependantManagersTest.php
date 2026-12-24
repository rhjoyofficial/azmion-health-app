<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\Scope;
use Carbon\CarbonImmutable;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decision 49 (lead, at the join of the account groups): inside the restore window a removed dependant belongs to
 * the managers of the family it was removed from who managed it at that moment and manage it today. The same rule as past the
 * window (FormerFamily), asked in the four places that offer the record: PersonAccess, the family page, the data rights page
 * and the restore itself.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** Ends the live row of $person in $group, as leaving does. */
function rdmLeave(FamilyGroup $group, Person $person): void
{
    $row = FamilyMember::query()->where('family_group_id', $group->id)->where('person_id', $person->id)->whereNull('left_at')->sole();
    $row->forceFill(['left_at' => CarbonImmutable::now()])->save();
}

/** $person in $group from this moment on. */
function rdmJoin(FamilyGroup $group, Person $person, bool $manages = true): void
{
    PeopleFixtures::adult($group, $person, $manages)->forceFill(['joined_at' => CarbonImmutable::now()])->save();
}

/** @return array{access: ?string, family: list<string>, rights: list<string>, requests: int} what $user is offered of $child */
function rdmOffered(User $user, Person $child): array
{
    app()->forgetScopedInstances();
    $basis = app(PersonAccess::class)->basis($user, $child->id, Scope::RemovedRecord);
    PeopleFixtures::web($user);
    [, $family] = PeopleFixtures::page('/app/family');
    [, $rights] = PeopleFixtures::page('/app/account/data-rights');

    return [
        'access' => $basis?->value,
        'family' => array_values(array_merge(...array_map(fn (array $group): array => array_column($group['removed'], 'personId'), $family['groups']))),
        'rights' => array_values(array_column(array_filter($rights['people'], fn (array $person): bool => $person['removed']), 'personId')),
        'requests' => count($rights['requests']['data']),
    ];
}

const RDM_NOTHING = ['access' => null, 'family' => [], 'rights' => [], 'requests' => 0];

it('offers a removed dependant to nobody who did not manage the family at the removal', function (string $who): void {
    [$father, , $group, $child] = RightsFixtures::family();
    [$aunt, $own] = PeopleFixtures::patient('Salma Khatun');
    if ($who !== 'joined afterwards') {
        rdmJoin($group, $own, manages: $who !== 'was in it without managing');
    }
    $this->clock->advance('1 hour');
    if ($who === 'left before and came back after') {
        rdmLeave($group, $own);
        $this->clock->advance('1 hour');
    }
    RightsFixtures::export($father, $child);
    RightsFixtures::remove($father, $group, $child);
    $this->clock->advance('1 hour');
    if ($who === 'was in it without managing') {
        rdmLeave($group, $own);
        $this->clock->advance('1 hour');
    }
    rdmJoin($group, $own);

    expect(rdmOffered($aunt, $child))->toBe(RDM_NOTHING)
        ->and(rdmOffered($father, $child))->toBe(['access' => 'family_manager', 'family' => [$child->id], 'rights' => [$child->id], 'requests' => 1]);
    PeopleFixtures::api('get', "/api/v1/profiles/{$child->id}/data-requests", [], PeopleFixtures::app($aunt))->assertNotFound();
    PeopleFixtures::web($aunt);
    PeopleFixtures::form('post', "/app/family/{$group->id}/dependants/{$child->id}/restore", [], '/app/family')->assertStatus(303)->assertSessionHasErrors('form');
    expect($child->refresh()->deleted_at)->not->toBeNull()
        ->and(DataRightsRequest::query()->where('person_id', $child->id)->count())->toBe(1);
})->with(['joined afterwards', 'left before and came back after', 'was in it without managing']);

it('keeps it for a manager who managed then, also after leaving and coming back, who can bring it back', function (bool $cameBack): void {
    [$father, , $group, $child] = RightsFixtures::family();
    [$aunt, $own] = PeopleFixtures::patient('Salma Khatun');
    rdmJoin($group, $own);
    $this->clock->advance('1 hour');
    RightsFixtures::remove($father, $group, $child);
    if ($cameBack) {
        $this->clock->advance('1 hour');
        rdmLeave($group, $own);
        $this->clock->advance('1 hour');
        rdmJoin($group, $own);
    }

    expect(rdmOffered($aunt, $child))->toBe(['access' => 'family_manager', 'family' => [$child->id], 'rights' => [$child->id], 'requests' => 0]);
    PeopleFixtures::form('post', "/app/family/{$group->id}/dependants/{$child->id}/restore", [], '/app/family')->assertStatus(303)->assertSessionHasNoErrors();
    expect($child->refresh()->deleted_at)->toBeNull();
})->with(['left and came back' => [true], 'managed all the time' => [false]]);

it('belongs to the family it was removed from, never to one the person was in before', function (): void {
    [$father, , $group, $child] = RightsFixtures::family();
    [$uncle, $own] = PeopleFixtures::patient('Rafiq Hasan');
    $before = PeopleFixtures::group($own);
    FamilyMember::factory()->dependant()->create([
        'family_group_id' => $before->id, 'person_id' => $child->id, 'relationship' => 'daughter',
        'joined_at' => CarbonImmutable::now()->subDays(3), 'left_at' => CarbonImmutable::now()->subDays(2),
    ]);
    FamilyMember::query()->where('person_id', $own->id)->update(['joined_at' => CarbonImmutable::now()->subDays(4)]);
    $this->clock->advance('1 hour');
    RightsFixtures::remove($father, $group, $child);

    expect(rdmOffered($uncle, $child))->toBe(RDM_NOTHING)
        ->and(rdmOffered($father, $child)['family'])->toBe([$child->id]);
});
