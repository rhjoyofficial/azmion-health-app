<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonSide;
use App\Modules\Accounts\Support\Scope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\PeopleFixtures;

/*
 * PersonSide::ofMany(): who hears of the bookings of many people at once (the reminders of one minute, plan-WP-15). It gives what
 * userIds() gives for each of them. The large comparison over every state stands in PersonAccessSameAnswerTest; here are the cases one
 * by one, each with the answer written out, and first the leak to fear: a caregiver of two people who may hear of one.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    [$this->other, $this->otherPerson] = PeopleFixtures::patient('Karim Uddin');
});

/** @param  list<string>  $scopes */
function sideCaresFor(User $caregiver, Person $person, array $scopes): CaregiverLink
{
    $link = CaregiverLink::factory()->active()->create(['person_id' => $person->id, 'caregiver_user_id' => $caregiver->id, 'invited_by' => $person->user_id]);
    foreach ($scopes as $scope) {
        AccessGrant::factory()->create([
            'person_id' => $person->id, 'grantee_type' => 'user', 'grantee_id' => $caregiver->id, 'scope' => $scope, 'source' => 'caregiver_link',
            'caregiver_link_id' => $link->id, 'valid_from' => now()->subMinute(), 'granted_by' => $person->user_id,
        ]);
    }

    return $link;
}

/**
 * The answer for many, after it was seen to be the answer for each.
 *
 * @param  list<string>  $ids
 * @return array<string, list<string>>
 */
function sideOf(array $ids, Scope $scope = Scope::Bookings): array
{
    app()->forgetScopedInstances();
    $many = app(PersonSide::class)->ofMany($ids, $scope);
    app()->forgetScopedInstances();
    foreach ($ids as $id) {
        expect($many[$id])->toBe(app(PersonSide::class)->userIds($id, $scope));
    }

    return $many;
}

it('lets a caregiver of two people hear only of the one whose bookings they may see', function (): void {
    [$caregiver] = PeopleFixtures::patient('Salma Khatun');
    sideCaresFor($caregiver, $this->person, ['bookings']);
    sideCaresFor($caregiver, $this->otherPerson, ['payments']);

    expect(sideOf([$this->person->id, $this->otherPerson->id]))->toBe([
        $this->person->id => [$this->user->id, $caregiver->id],
        $this->otherPerson->id => [$this->other->id],
    ])->and(sideOf([$this->otherPerson->id, $this->person->id], Scope::Payments))->toBe([
        $this->otherPerson->id => [$this->other->id, $caregiver->id],
        $this->person->id => [$this->user->id],
    ]);
});

it('names both parents of a child, and not who left the family or whose login is shut', function (): void {
    $group = PeopleFixtures::group($this->person);
    PeopleFixtures::adult($group, $this->otherPerson);
    [, $leftPerson] = PeopleFixtures::patient('Left One');
    PeopleFixtures::adult($group, $leftPerson);
    [$locked, $lockedPerson] = PeopleFixtures::patient('Locked One');
    PeopleFixtures::adult($group, $lockedPerson);
    [$closed, $closedPerson] = PeopleFixtures::patient('Closed One');
    PeopleFixtures::adult($group, $closedPerson);
    $child = PeopleFixtures::dependant($group);
    FamilyMember::query()->where('person_id', $leftPerson->id)->toBase()->update(['left_at' => now()]);
    DB::table('users')->where('id', $locked->id)->update(['status' => 'locked']);
    DB::table('users')->where('id', $closed->id)->update(['status' => 'closed', 'closed_at' => now()]);

    expect(sideOf([$child->id])[$child->id])->toEqualCanonicalizing([$this->user->id, $this->other->id])
        // Whatever one person's own login is worth when it is shut, many get the same answer (sideOf compares).
        ->and(array_keys(sideOf([$closedPerson->id, $lockedPerson->id])))->toBe([$closedPerson->id, $lockedPerson->id]);
});

it('ends with the link, with the grant and with a revoked grant', function (string $table, string $column, string $field, ?int $minutes): void {
    [$caregiver] = PeopleFixtures::patient('Salma Khatun');
    $link = sideCaresFor($caregiver, $this->person, ['bookings']);
    expect(sideOf([$this->person->id])[$this->person->id])->toBe([$this->user->id, $caregiver->id]);
    DB::table($table)->where($column, $link->id)->update([$field => now()->addMinutes((int) $minutes)]);
    $this->clock->advance('2 minutes');

    expect(sideOf([$this->person->id])[$this->person->id])->toBe([$this->user->id]);
})->with([
    'the link has run out' => ['caregiver_links', 'id', 'valid_until', 1],
    'the grant has run out' => ['access_grants', 'caregiver_link_id', 'valid_until', 1],
    'the grant was revoked' => ['access_grants', 'caregiver_link_id', 'revoked_at', 0],
]);

it('names nobody for a person who is erased, removed, switched off or unknown, and each person once', function (): void {
    $group = PeopleFixtures::group($this->person);
    [$erased, $removed, $off] = [PeopleFixtures::dependant($group, 'One'), PeopleFixtures::dependant($group, 'Two'), PeopleFixtures::dependant($group, 'Three')];
    DB::table('persons')->where('id', $erased->id)->update(['erased_at' => now()]);
    $this->clock->advance('1 day');
    DB::table('family_members')->where('person_id', $removed->id)->update(['left_at' => now()]);
    DB::table('persons')->where('id', $removed->id)->update(['deleted_at' => now()]);
    DeletionFixtures::off($off, $this->user);
    $nobody = (string) Str::uuid7();

    expect(sideOf([$erased->id, $removed->id, $off->id, $nobody, 'no uuid', $this->person->id, $this->person->id]))->toBe([
        $erased->id => [], $removed->id => [], $off->id => [], $nobody => [], 'no uuid' => [], $this->person->id => [$this->user->id],
    ])->and(app(PersonSide::class)->ofMany([], Scope::Bookings))->toBe([])
        // Inside its restore window the managers hold the removed record and nothing else.
        ->and(sideOf([$removed->id], Scope::RemovedRecord)[$removed->id])->toBe(app(PersonSide::class)->userIds($removed->id, Scope::RemovedRecord));
});

it('does not name somebody the papers were only shared with', function (): void {
    PeopleFixtures::share($this->person, $this->other, ['bookings']);

    expect(sideOf([$this->person->id])[$this->person->id])->toBe([$this->user->id]);
});

it('asks as many statements for forty people as for two, and leaves nothing in the memo', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
    $ids = [$this->person->id, $this->otherPerson->id];
    for ($i = 0; $i < 38; $i++) {
        $ids[] = PeopleFixtures::patient("Patient {$i}")[1]->id;
    }
    $count = function (array $of): int {
        app()->forgetScopedInstances();
        $side = app(PersonSide::class);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $side->ofMany($of, Scope::Bookings);
        $asked = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $asked;
    };
    expect($count($ids))->toBe($count(array_slice($ids, 0, 2)))->toBeLessThanOrEqual(6);

    app()->forgetScopedInstances();
    app(PersonSide::class)->ofMany($ids, Scope::Bookings);
    DB::table('access_grants')->where('grantee_id', $caregiver->id)->update(['revoked_at' => now()]);
    expect(app(PersonAccess::class)->basis($caregiver, $this->person->id, Scope::Bookings))->toBeNull();
});

it('names nobody for a person who was removed between two batches, whatever was read before', function (): void {
    $group = PeopleFixtures::group($this->person);
    $child = PeopleFixtures::dependant($group);
    app()->forgetScopedInstances();
    $side = app(PersonSide::class);
    // The answer of before the removal is in the memo of the same request; reading ahead does not take it out, because no row comes back.
    expect(app(PersonAccess::class)->basis($this->user, $child->id, Scope::Bookings))->not->toBeNull()
        ->and($side->ofMany([$child->id], Scope::Bookings)[$child->id])->toBe([$this->user->id]);
    app(PersonAccess::class)->basis($this->user, $child->id, Scope::Bookings);
    DB::table('persons')->where('id', $child->id)->update(['deleted_at' => now()]);

    expect($side->ofMany([$child->id], Scope::Bookings)[$child->id])->toBe([]);
});

it('gives a removed and a switched-off person the side they have one by one, in every scope', function (): void {
    $group = PeopleFixtures::group($this->person);
    [$removedChild, $offChild] = [PeopleFixtures::dependant($group, 'One'), PeopleFixtures::dependant($group, 'Two')];
    [, $removed] = PeopleFixtures::patient('Rahima Begum');
    DB::table('persons')->whereIn('id', [$removedChild->id, $removed->id])->update(['deleted_at' => now()]);
    DeletionFixtures::off($offChild, $this->user);
    DeletionFixtures::off($this->otherPerson, $this->other);
    $ids = [$removedChild->id, $removed->id, $offChild->id, $this->otherPerson->id];
    foreach (Scope::cases() as $scope) {
        // sideOf() compares each with userIds().
        expect(array_keys(sideOf($ids, $scope)))->toBe($ids);
    }
    $families = app(Families::class);
    $names = fn (array $users): array => array_map(fn (User $user): string => $user->id, $users);

    // basis() says the no, not the list of the managers.
    expect(array_map($names, $families->managersOfIds($ids)))->toBe(array_combine($ids, array_map(fn (string $id): array => $names($families->managersOfId($id)), $ids)))
        ->and(array_map(count(...), array_values($families->managersOfIds($ids))))->toBe([1, 1, 1, 1]);
});
