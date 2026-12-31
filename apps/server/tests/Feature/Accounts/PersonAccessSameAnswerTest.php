<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\PatientIds;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonSide;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Doctors\Models\Doctor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\HelperFixtures;
use Tests\Support\PersonAccessBefore;

/*
 * Speed package: who managed a REMOVED person is asked in a statement of its own, only about a removed person. Everybody must get
 * the answer they got before. Every viewer of a world is asked about every person of it, for all scopes, at four moments, by the
 * old class (Tests\Support\PersonAccessBefore) and by the new one. How often each basis came out is counted, so the comparison
 * cannot be green because everything was "no". The rules themselves stand in PersonAccessMatrixTest.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->now = CarbonImmutable::now();
});

/** @return array{0: User, 1: Person} */
function pasPatient(): array
{
    $user = FactorsFixtures::user(['PAT']);

    return [$user, Person::factory()->create(['user_id' => $user->id, 'created_by' => $user->id])];
}

/** @param array<string, mixed> $row */
function pasMember(FamilyGroup $group, Person $person, string $role, array $row = []): void
{
    FamilyMember::factory()->create([
        'family_group_id' => $group->id, 'person_id' => $person->id, 'member_role' => $role, 'can_manage_dependants' => $role !== 'dependant',
        'relationship' => match ($role) {
            'holder' => null, 'adult' => 'spouse', default => 'son'
        },
        'joined_at' => CarbonImmutable::now()->subDays(100), ...$row,
    ]);
}

/** @param array<string, mixed> $row */
function pasChild(FamilyGroup $group, User $by, array $row = []): Person
{
    $person = Person::factory()->dependant()->create(['created_by' => $by->id]);
    pasMember($group, $person, 'dependant', $row);

    return $person;
}

function pasRemoved(FamilyGroup $group, User $by, int $daysAgo): Person
{
    $at = CarbonImmutable::now()->subDays($daysAgo);
    $person = pasChild($group, $by, ['left_at' => $at]);
    DB::table('persons')->where('id', $person->id)->update(['deleted_at' => $at]);

    return $person;
}

/**
 * One family with everybody a rule of plan-WP-08 decisions 3, 49 and 51 names, a second family, and grants in every state.
 *
 * @return array{0: array<string, User>, 1: array<string, Person>}
 */
function pasWorld(): array
{
    $now = CarbonImmutable::now();
    [$holder, $holderP] = pasPatient();
    $group = FamilyGroup::factory()->create(['max_members_snapshot' => 30]);
    pasMember($group, $holderP, 'holder');
    [$manager, $managerP] = pasPatient();
    pasMember($group, $managerP, 'adult');
    [$plain, $plainP] = pasPatient();
    pasMember($group, $plainP, 'adult', ['can_manage_dependants' => false]);
    [$left, $leftP] = pasPatient();
    pasMember($group, $leftP, 'adult', ['left_at' => $now->subDay()]);
    // Came after the removals below, so they never managed those people.
    [$late, $lateP] = pasPatient();
    pasMember($group, $lateP, 'adult', ['joined_at' => $now->subDays(2)]);
    // Left and came back: the older row speaks for them.
    [$back, $backP] = pasPatient();
    pasMember($group, $backP, 'adult', ['left_at' => $now->subDays(3)]);
    pasMember($group, $backP, 'adult', ['joined_at' => $now->subDay()]);
    [$locked, $lockedP] = pasPatient();
    pasMember($group, $lockedP, 'adult');
    [$other, $otherP] = pasPatient();
    $second = FamilyGroup::factory()->create();
    pasMember($second, $otherP, 'holder');
    [$carer] = pasPatient();
    [$lockedCarer] = pasPatient();
    [$stranger] = pasPatient();
    $doctor = Doctor::factory()->create();

    $people = [
        'holder' => $holderP, 'manager' => $managerP, 'plain' => $plainP, 'left' => $leftP, 'other' => $otherP,
        'child' => pasChild($group, $holder), 'otherChild' => pasChild($second, $other),
        'removed' => pasRemoved($group, $holder, 5), 'removedNearlyOut' => pasRemoved($group, $holder, 29), 'removedLongAgo' => pasRemoved($group, $holder, 40),
        'removedToday' => pasRemoved($group, $holder, 0), 'removedAndOff' => pasRemoved($group, $holder, 4), 'removedAndErased' => pasRemoved($group, $holder, 4),
        'restored' => pasRemoved($group, $holder, 6), 'erased' => pasChild($group, $holder), 'off' => pasChild($group, $holder), 'moved' => pasChild($group, $holder, ['left_at' => $now->subDay()]),
    ];
    DB::table('persons')->where('id', $people['restored']->id)->update(['deleted_at' => null]);
    pasMember($group, $people['restored'], 'dependant', ['joined_at' => $now->subDays(1)]);
    [$movedUser] = pasPatient();
    DB::table('persons')->where('user_id', $movedUser->id)->update(['user_id' => null, 'erased_at' => $now]);
    DB::table('persons')->where('id', $people['moved']->id)->update(['user_id' => $movedUser->id, 'own_account_moved_at' => $now->subDay()]);

    // Links and shares in every state, on people in every state.
    $ends = ['none' => null, 'past' => $now->subMinute(), 'soon' => $now->addDay(), 'far' => $now->addDays(60)];
    $scopes = ['profile', 'bookings', 'consults', 'prescriptions', 'vault_all', 'payments', 'recordings', 'act_for', 'consult_on_behalf'];
    $grant = fn (Person $person, string $type, string $to, string $scope, array $row): AccessGrant => AccessGrant::factory()->create([
        'person_id' => $person->id, 'grantee_type' => $type, 'grantee_id' => $to, 'scope' => $scope, 'valid_from' => $now->subDays(2), 'granted_by' => $holder->id, ...$row,
    ]);
    $n = 0;
    foreach ($people as $person) {
        foreach ([$carer, $lockedCarer, $plain] as $caregiver) {
            $n++;
            $linkEnd = array_values($ends)[$n % 4];
            $link = CaregiverLink::factory()->active()->create([
                'person_id' => $person->id, 'caregiver_user_id' => $caregiver->id, 'invited_by' => $holder->id, 'accepted_at' => $now->subDays(10), 'valid_until' => $linkEnd,
                ...($n % 7 === 0 ? ['status' => 'revoked', 'revoked_at' => $now->subHour()] : []),
            ]);
            foreach ($scopes as $k => $scope) {
                $grant($person, 'user', $caregiver->id, $scope, [
                    'source' => 'caregiver_link', 'caregiver_link_id' => $link->id, 'valid_until' => array_values($ends)[($n + $k) % 4],
                    ...(($n + $k) % 5 === 0 ? ['revoked_at' => $now->subHour()] : []), ...(($n + $k) % 6 === 0 ? ['valid_from' => $now->addHours(3), 'valid_until' => null] : []),
                ]);
            }
        }
        foreach ([$plain, $left, $late, $locked, $stranger, $other] as $k => $user) {
            foreach (['profile', 'consults', 'bookings'] as $m => $scope) {
                $grant($person, 'user', $user->id, $scope, ['valid_until' => array_values($ends)[($n + $k + $m) % 4], ...(($n + $k + $m) % 5 === 0 ? ['revoked_at' => $now->subHour()] : [])]);
            }
            $grant($person, 'user', $user->id, 'vault_item', ['item_type' => 'vault_record', 'item_id' => PAS_ITEM]);
        }
        $grant($person, 'doctor', $doctor->id, 'vault_all', ['valid_until' => $now->addDays(1 + $n % 3)]);
        $grant($person, 'doctor', $doctor->id, 'vault_item', ['item_type' => 'vault_record', 'item_id' => PAS_ITEM, 'valid_until' => $now->addDays(7)]);
    }

    DB::table('persons')->whereIn('id', [$people['erased']->id, $people['removedAndErased']->id])->update(['erased_at' => $now->subHour()]);
    DeletionFixtures::off($people['off'], $holder);
    DeletionFixtures::off($people['removedAndOff'], $holder);
    DB::table('users')->whereIn('id', [$locked->id, $lockedCarer->id])->update(['status' => 'locked']);

    return [
        ['holder' => $holder, 'manager' => $manager, 'plain' => $plain, 'left' => $left, 'late' => $late, 'back' => $back, 'locked' => $locked->refresh(), 'other' => $other,
            'carer' => $carer, 'lockedCarer' => $lockedCarer->refresh(), 'stranger' => $stranger, 'doctor' => $doctor->user, 'moved' => $movedUser, 'staff' => FactorsFixtures::user(['ADM'], kind: 'staff')],
        $people,
    ];
}

const PAS_ITEM = '01942a2f-7f00-7000-8000-00000000000a';

/** @return array<string, string|null> the answer for every scope, for the item, for another item, and "any basis" */
function pasAnswers(PersonAccess|PersonAccessBefore $access, User $viewer, Person $person): array
{
    $out = [];
    foreach (Scope::cases() as $scope) {
        $out[$scope->value] = $access->basis($viewer, $person->id, $scope)?->value;
    }
    $out['this item'] = $access->basis($viewer, $person->id, Scope::VaultItem, strtoupper(PAS_ITEM))?->value;
    $out['another item'] = $access->basis($viewer, $person->id, Scope::VaultItem, (string) Str::uuid7())?->value;
    $out['any'] = $access->anyBasis($viewer, $person->id)?->value;

    return $out;
}

/** @return list<string> the statements $ask sends that ask who managed a removed person */
function pasRemovedQuestions(Closure $ask): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $ask();
    $asked = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    return array_values(array_filter($asked, fn (string $sql): bool => str_contains($sql, 'then_in')));
}

it('leaves out nobody whom a viewer stands by when it lists their side', function (): void {
    [$viewers, $people] = pasWorld();
    $yes = 0;
    foreach ($viewers as $name => $viewer) {
        app()->forgetScopedInstances();
        $side = app(PatientIds::class)->sideOf($viewer)['persons'];
        foreach ($people as $who => $person) {
            $stands = app(PersonAccess::class)->standsBy($viewer, $person->id);
            expect(in_array($person->id, $side, true))->toBe($stands, "{$name} and {$who}");
            $yes += $stands ? 1 : 0;
        }
    }
    expect($yes)->toBeGreaterThan(40);
});

it('gives every viewer the answer of before about every person, in every scope and at four moments', function (): void {
    [$viewers, $people] = pasWorld();
    $yes = [];
    $asked = 0;
    foreach (['now' => 0, 'after the first ends' => 2, 'after a restore window' => 3, 'after every window' => 70] as $moment => $days) {
        $this->clock->set($this->now->addDays($days));
        app()->forgetScopedInstances();
        [$old, $new] = [app(PersonAccessBefore::class), app(PersonAccess::class)];
        foreach ($viewers as $who => $viewer) {
            foreach ($people as $whom => $person) {
                $before = pasAnswers($old, $viewer, $person);
                expect(pasAnswers($new, $viewer, $person))->toBe($before, "{$who} about {$whom}, {$moment}");
                foreach ($before as $scope => $basis) {
                    $asked++;
                    $key = ($basis ?? 'nobody').($scope === 'removed_record' || $scope === 'switched_off_record' ? " {$scope}" : '');
                    $yes[$key] = ($yes[$key] ?? 0) + 1;
                }
            }
        }
    }

    expect($asked)->toBe(4 * count($viewers) * count($people) * (count(Scope::cases()) + 3));
    // At least this often each, so that a world that lost its links or its removals is seen.
    foreach (['own' => 200, 'family_manager' => 400, 'caregiver' => 150, 'shared' => 140, 'family_manager removed_record' => 20, 'family_manager switched_off_record' => 10, 'nobody' => 5000] as $basis => $least) {
        expect($yes[$basis] ?? 0)->toBeGreaterThanOrEqual($least, "{$basis}: ".json_encode($yes));
    }
});

it('never asks who managed a removed person while the person is not removed, or is erased', function (string $whom): void {
    [$viewers, $people] = pasWorld();
    app()->forgetScopedInstances();

    expect(pasRemovedQuestions(fn () => pasAnswers(app(PersonAccess::class), $viewers['holder'], $people[$whom])))->toBe([]);
})->with(['child', 'holder', 'manager', 'off', 'erased', 'moved', 'restored', 'removedAndErased']);

it('asks it once about a removed person, whatever the number of scopes, and again after forget()', function (): void {
    [$viewers, $people] = pasWorld();
    app()->forgetScopedInstances();
    $access = app(PersonAccess::class);

    expect(pasRemovedQuestions(fn () => pasAnswers($access, $viewers['holder'], $people['removed'])))->toHaveCount(1)
        ->and(pasRemovedQuestions(fn () => pasAnswers($access, $viewers['holder'], $people['removed'])))->toBe([]);
    $access->forget();
    expect(pasRemovedQuestions(fn () => pasAnswers($access, $viewers['holder'], $people['removed'])))->toHaveCount(1);
});

it('says no to a locked login about a removed person it managed, and yes to the same login while it is active', function (): void {
    [$viewers, $people] = pasWorld();
    app()->forgetScopedInstances();
    expect(app(PersonAccess::class)->basis($viewers['locked'], $people['removed']->id, Scope::RemovedRecord))->toBeNull();

    DB::table('users')->where('id', $viewers['locked']->id)->update(['status' => 'active']);
    app()->forgetScopedInstances();
    expect(app(PersonAccess::class)->basis($viewers['locked'], $people['removed']->id, Scope::RemovedRecord))->toBe(PersonBasis::FamilyManager);
});

/*
 * plan-WP-15: the same facts for many pairs in one statement (the reminders of one minute, the notice centre). It fills the memo and
 * decides nothing.
 */

it('answers the same after reading ahead, for every pair, every scope and at four moments', function (): void {
    [$viewers, $people] = pasWorld();
    $pairs = [];
    foreach ($viewers as $viewer) {
        foreach ($people as $person) {
            $pairs[] = [$viewer->id, $person->id];
        }
    }
    foreach (['now' => 0, 'after the first ends' => 2, 'after a restore window' => 3, 'after every window' => 70] as $moment => $days) {
        $this->clock->set($this->now->addDays($days));
        app()->forgetScopedInstances();
        $single = app(PersonAccess::class);
        app()->forgetScopedInstances();
        $ahead = app(PersonAccess::class);
        expect($ahead === $single)->toBeFalse();
        $ahead->readAhead($pairs);
        foreach ($viewers as $who => $viewer) {
            foreach ($people as $whom => $person) {
                expect(pasAnswers($ahead, $viewer, $person))->toBe(pasAnswers($single, $viewer, $person), "{$who} about {$whom}, {$moment}");
            }
        }
    }
});

/** How many statements $ask sends. */
function pasStatements(Closure $ask): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $ask();
    $asked = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $asked;
}

it('asks one statement for all pairs, and none again for a person who is there; a removed one is asked singly', function (): void {
    [$viewers, $people] = pasWorld();
    app()->forgetScopedInstances();
    $access = app(PersonAccess::class);
    $there = array_filter($people, fn (Person $person): bool => $person->refresh()->deleted_at === null);
    $pairs = [];
    foreach ($viewers as $viewer) {
        foreach ($people as $person) {
            $pairs[] = [$viewer->id, $person->id];
        }
    }

    expect(pasStatements(fn () => $access->readAhead($pairs)))->toBe(1)
        ->and(count($there))->toBeGreaterThan(8)
        ->and(pasStatements(function () use ($access, $viewers, $there): void {
            foreach ($viewers as $viewer) {
                foreach ($there as $person) {
                    $access->basis($viewer, $person->id, Scope::Bookings);
                }
            }
        }))->toBe(0)
        // Its two statements, as without reading ahead (a third would read the setting of the restore window).
        ->and(pasStatements(fn () => $access->basis($viewers['holder'], $people['removed']->id, Scope::Bookings)))->toBe(2);
});

it('asks one statement for each 500 pairs, whoever stands twice in the list counts once', function (): void {
    [$user, $person] = pasPatient();
    $pairs = [[$user->id, $person->id], [$user->id, strtoupper($person->id)]];
    for ($i = 0; $i < 500; $i++) {
        $pairs[] = [$user->id, (string) Str::uuid7()];
    }
    app()->forgetScopedInstances();
    $access = app(PersonAccess::class);

    expect(pasStatements(fn () => $access->readAhead($pairs)))->toBe(2)
        ->and(pasStatements(fn () => $access->readAhead(array_slice($pairs, 0, 500))))->toBe(1)
        ->and(pasStatements(fn () => $access->readAhead([])))->toBe(0);
});

it('remembers nothing about an id that is nobody: it is asked singly, and forget() takes away what was read ahead', function (): void {
    [$user, $person] = pasPatient();
    app()->forgetScopedInstances();
    $access = app(PersonAccess::class);
    $nobody = (string) Str::uuid7();
    $access->readAhead([[$user->id, $nobody], [$user->id, 'no uuid'], ['no uuid', $person->id], [$user->id, $person->id]]);
    expect(pasStatements(fn () => $access->basis($user, $nobody, Scope::Bookings)))->toBe(1)
        ->and($access->basis($user, $nobody, Scope::Bookings))->toBeNull()
        ->and($access->basis($user, $person->id, Scope::Bookings))->toBe(PersonBasis::Own);

    DB::table('persons')->where('id', $person->id)->update(['erased_at' => CarbonImmutable::now()]);
    expect($access->basis($user, $person->id, Scope::Bookings))->toBe(PersonBasis::Own);
    $access->forget();
    expect($access->basis($user, $person->id, Scope::Bookings))->toBeNull();
});

it('gives a viewer of two people the scope of each of them, never of the other', function (): void {
    [$holder, $person] = pasPatient();
    [$otherLogin, $other] = pasPatient();
    [$carer] = pasPatient();
    foreach ([[$person, 'bookings', $holder], [$other, 'payments', $otherLogin]] as [$whom, $scope, $by]) {
        $link = CaregiverLink::factory()->active()->create(['person_id' => $whom->id, 'caregiver_user_id' => $carer->id, 'invited_by' => $by->id]);
        AccessGrant::factory()->create(['person_id' => $whom->id, 'grantee_type' => 'user', 'grantee_id' => $carer->id, 'scope' => $scope,
            'source' => 'caregiver_link', 'caregiver_link_id' => $link->id, 'valid_from' => CarbonImmutable::now()->subMinute(), 'granted_by' => $by->id]);
    }
    app()->forgetScopedInstances();
    $access = app(PersonAccess::class);
    $access->readAhead([[$carer->id, $person->id], [$carer->id, $other->id], [$holder->id, $person->id], [$holder->id, $other->id]]);

    expect($access->basis($carer, $person->id, Scope::Bookings))->toBe(PersonBasis::Caregiver)
        ->and($access->basis($carer, $person->id, Scope::Payments))->toBeNull()
        ->and($access->basis($carer, $other->id, Scope::Payments))->toBe(PersonBasis::Caregiver)
        ->and($access->basis($carer, $other->id, Scope::Bookings))->toBeNull()
        ->and($access->basis($holder, $person->id, Scope::Bookings))->toBe(PersonBasis::Own)
        ->and($access->basis($holder, $other->id, Scope::Bookings))->toBeNull();
});

it('names the same side for many people at once as for each of them, in every scope and at four moments', function (): void {
    [, $people] = pasWorld();
    $ids = array_values(array_map(fn (Person $person): string => $person->id, $people));
    $named = 0;
    foreach ([0, 2, 3, 70] as $days) {
        $this->clock->set($this->now->addDays($days));
        foreach (Scope::cases() as $scope) {
            app()->forgetScopedInstances();
            $many = app(PersonSide::class)->ofMany($ids, $scope);
            expect(array_keys($many))->toBe($ids);
            foreach ($people as $whom => $person) {
                app()->forgetScopedInstances();
                $one = app(PersonSide::class)->userIds($person->id, $scope);
                expect($many[$person->id])->toBe($one, "{$whom}, {$scope->value}, after {$days} days");
                $named += count($one);
            }
        }
    }

    // Not green because nobody was named.
    expect($named)->toBeGreaterThan(300);
});

// WP-13a: standsBy() only ever takes a right away (nobody decides about the money of their own side), so a "no" too many is the leak to fear.
it('says "on their side" alike with and without reading ahead, and wherever there is any right at all', function (): void {
    [$viewers, $people] = pasWorld();
    $pairs = [];
    foreach ($viewers as $viewer) {
        foreach ($people as $person) {
            $pairs[] = [$viewer->id, $person->id];
        }
    }
    $said = ['yes' => 0, 'no' => 0, 'yes without any right' => 0];
    foreach ([0, 2, 3, 70] as $days) {
        $this->clock->set($this->now->addDays($days));
        app()->forgetScopedInstances();
        $single = app(PersonAccess::class);
        app()->forgetScopedInstances();
        $ahead = app(PersonAccess::class);
        $ahead->readAhead($pairs);
        foreach ($viewers as $who => $viewer) {
            foreach ($people as $whom => $person) {
                $stands = $single->standsBy($viewer, $person->id);
                $hasRight = array_filter(pasAnswers($single, $viewer, $person)) !== [];
                expect($ahead->standsBy($viewer, $person->id))->toBe($stands, "{$who} about {$whom}, after {$days} days")
                    ->and($stands || ! $hasRight)->toBeTrue("{$who} has a right about {$whom}, after {$days} days");
                $said[$stands ? 'yes' : 'no']++;
                $said['yes without any right'] += $stands && ! $hasRight ? 1 : 0;
            }
        }
    }

    expect($said['yes'])->toBeGreaterThan(200)->and($said['no'])->toBeGreaterThan(100)->and($said['yes without any right'])->toBeGreaterThan(20);
});

it('reads the open session of a health worker ahead too: the same answer, and a question of its own only for whom they help', function (): void {
    [, $helped] = pasPatient();
    [, $another] = pasPatient();
    $worker = HelperFixtures::worker();
    HelperFixtures::session($worker, $helped);
    app()->forgetScopedInstances();
    $access = app(PersonAccess::class);
    $access->readAhead([[$worker->id, $helped->id], [$worker->id, $another->id]]);

    expect(pasStatements(fn () => $access->basis($worker, $another->id, Scope::Bookings)))->toBe(0)
        ->and($access->basis($worker, $another->id, Scope::Bookings))->toBeNull()
        ->and($access->standsBy($worker, $another->id))->toBeFalse()
        ->and($access->basis($worker, $helped->id, Scope::Bookings))->toBe(PersonBasis::Assisted)
        ->and($access->standsBy($worker, $helped->id))->toBeTrue();
});
