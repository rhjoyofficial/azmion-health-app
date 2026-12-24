<?php

declare(strict_types=1);

use App\Core\DataRights\ExportBundle;
use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\PeopleLists;
use App\Modules\Accounts\Support\Sections\FamilySection;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\OwnMoveFixtures;
use Tests\Support\PeopleFixtures;

/*
 * Finding 3 of the final walk of WP-08: the relation of a member ("Mother", "Husband or wife") is one word, written once by
 * whoever invited or added them, and true for that person alone. Only they read it; everybody else reads the name and the
 * role. Nobody turns the word round.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** Rahima holds the family, invited Kamal as her husband and added her mother Selina. @return array{0: User, 1: Person, 2: User, 3: Person, 4: Person, 5: FamilyGroup} */
function relFamily(): array
{
    [$rahima, $own] = PeopleFixtures::patient('Rahima Begum');
    [$kamal, $his] = PeopleFixtures::patient('Kamal Hossain');
    $group = PeopleFixtures::group($own);
    $selina = PeopleFixtures::dependant($group, 'Selina Parvin', '1950-02-01', 'mother');
    relJoined($group, $rahima, $kamal, $his, 'spouse');

    return [$rahima, $own, $kamal, $his, $selina, $group];
}

/** $to accepted the invitation $by wrote with this word. */
function relJoined(FamilyGroup $group, User $by, User $to, Person $person, string $word): void
{
    $now = CarbonImmutable::now();
    AccountInvitation::factory()->create(['family_group_id' => $group->id, 'invited_by' => $by->id, 'relationship' => $word, 'status' => 'accepted', 'accepted_user_id' => $to->id, 'responded_at' => $now]);
    PeopleFixtures::adult($group, $person)->forceFill(['relationship' => $word])->save();
}

/** @return array<string, string|null> name => the relation $viewer reads on the family page, checked against the page contract */
function relPage(User $viewer): array
{
    PeopleFixtures::web($viewer->refresh());
    [$component, $props] = PeopleFixtures::page('/app/family');
    expect(AccountsPagesContract::mismatches($component, $props))->toBe([]);

    return collect($props['groups'][0]['members'])->pluck('relationship', 'name')->sortKeys()->all();
}

it('shows the word on the family page to the one who wrote it, and to nobody else', function (): void {
    [$rahima, , $kamal] = relFamily();

    expect(relPage($rahima))->toBe(['Kamal Hossain' => 'spouse', 'Rahima Begum' => null, 'Selina Parvin' => 'mother'])
        ->and(relPage($kamal))->toBe(['Kamal Hossain' => null, 'Rahima Begum' => null, 'Selina Parvin' => null]);
});

it('stays so after the family was handed over', function (): void {
    [$rahima, , $kamal, $his, , $group] = relFamily();
    PeopleFixtures::web($rahima, stepUp: true);
    $member = FamilyMember::query()->where('person_id', $his->id)->sole();
    PeopleFixtures::form('post', "/app/family/{$group->id}/holder", ['member_id' => $member->id], '/app/family')->assertSessionHasNoErrors();

    expect(relPage($kamal))->toBe(['Kamal Hossain' => null, 'Rahima Begum' => null, 'Selina Parvin' => null])
        ->and(relPage($rahima))->toBe(['Kamal Hossain' => 'spouse', 'Rahima Begum' => null, 'Selina Parvin' => 'mother']);
});

it('says the same on the page of the member', function (): void {
    [$rahima, , $kamal, $his, $selina] = relFamily();
    $word = function (User $viewer, Person $person): ?string {
        PeopleFixtures::web($viewer->refresh());
        [$component, $props] = PeopleFixtures::page("/app/people/{$person->id}");
        expect(AccountsPagesContract::mismatches($component, $props))->toBe([])->and($props['membership'])->toHaveKey('relationship');

        return $props['membership']['relationship'];
    };

    expect($word($rahima, $selina))->toBe('mother')->and($word($kamal, $selina))->toBeNull();
    PeopleFixtures::share($his, $rahima, ['profile']);
    expect($word($rahima, $his))->toBe('spouse');
});

it('says the same in the app', function (): void {
    [$rahima, , $kamal] = relFamily();
    $words = fn (User $viewer): array => collect(PeopleFixtures::api('GET', '/api/v1/families/mine', [], PeopleFixtures::app($viewer->refresh()))->assertOk()->json('data.0.members'))
        ->pluck('relationship', 'name')->sortKeys()->all();

    expect($words($rahima))->toBe(['Kamal Hossain' => 'spouse', 'Rahima Begum' => null, 'Selina Parvin' => 'mother'])
        ->and($words($kamal))->toBe(['Kamal Hossain' => null, 'Rahima Begum' => null, 'Selina Parvin' => null]);
});

it('takes the last invitation of somebody who left and was invited again by another holder', function (): void {
    [$rahima, , $kamal, , , $group] = relFamily();
    [$nadia, $hers] = PeopleFixtures::patient('Nadia');
    relJoined($group, $rahima, $nadia, $hers, 'sibling');
    DB::table('family_members')->where('person_id', $hers->id)->update(['left_at' => CarbonImmutable::now()]);
    $this->clock->advance('1 day');
    relJoined($group, $kamal, $nadia, $hers, 'other');

    expect(relPage($rahima)['Nadia'])->toBeNull()->and(relPage($kamal)['Nadia'])->toBe('other')->and(relPage($nadia)['Nadia'])->toBeNull();
});

it('keeps the word of the parent for a young person who moved to an own account and stayed', function (): void {
    [$holder, , , $child] = OwnMoveFixtures::family();
    [$young] = OwnMoveFixtures::young();
    OwnMoveFixtures::accept($young, OwnMoveFixtures::started($holder, $child, $young))->assertSessionHasNoErrors();
    PeopleFixtures::web($young->refresh());
    PeopleFixtures::form('post', '/app/family/stay', ['ticks' => ['family_membership' => true], 'versions' => ['family_membership' => 1]], '/app/family/stay')->assertSessionHasNoErrors();

    expect(relPage($holder)['Farid'])->toBe('son')->and(relPage($young)['Farid'])->toBeNull();
});

it('says the same in the list of people to pick', function (): void {
    [$rahima, , $kamal, , $selina] = relFamily();
    $picked = fn (User $viewer): array => collect(app(PeopleLists::class)->pickable($viewer->refresh()))->firstWhere('personId', $selina->id);

    expect($picked($rahima))->toMatchArray(['kind' => 'dependant', 'relationship' => 'mother'])
        ->and($picked($kamal))->toMatchArray(['kind' => 'dependant', 'relationship' => null]);
});

it('says the same about the others in the copy of the data, and keeps what is stored about the person', function (): void {
    [, $own, , $his, $selina] = relFamily();
    $copy = function (Person $person): array {
        app(FamilySection::class)->export($person->id, $bundle = new ExportBundle);

        return json_decode((string) json_encode($bundle->sections()[FamilySection::KEY]), true);
    };
    $related = fn (array $part): array => collect($part['resources'])->mapWithKeys(fn (array $row): array => [$row['name'][0]['text'] => $row['relationship'][0]['text']])->sortKeys()->all();

    expect($related($copy($own)))->toBe(['Kamal Hossain' => 'family: adult, spouse', 'Selina Parvin' => 'family: dependant, mother'])
        ->and($related($copy($his)))->toBe(['Rahima Begum' => 'family: holder', 'Selina Parvin' => 'family: dependant'])
        ->and($related($copy($selina)))->toBe(['Kamal Hossain' => 'family: adult', 'Rahima Begum' => 'family: holder'])
        // The line about the own place in the family still says how they are written down there.
        ->and(json_encode($copy($his)))->toContain('spouse')
        ->and(substr_count((string) json_encode($copy($his)), 'mother'))->toBe(0);
});
