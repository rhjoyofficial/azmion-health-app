<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\Scope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\DeletionFixtures;
use Tests\Support\PersonAccessBefore;
use Tests\Support\RacePair;

/*
 * PersonAccess asks about a removed person in two statements (speed package). Here somebody else commits a change exactly between
 * the two, on a second connection. The old class, which asked everything in one statement, says what was true before the change and
 * what is true after it. A yes in the middle must be a yes after it as well: never one that no moment ever gave.
 */

const ACCESS_BETWEEN = 'access_between';

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    $this->pair = new RacePair;
    config(['database.connections.'.ACCESS_BETWEEN => config('database.connections.race_pair_first')]);
    DB::purge(ACCESS_BETWEEN);
});

afterEach(function (): void {
    DB::purge(ACCESS_BETWEEN);
    $this->pair->down();
});

/** A child removed five days ago, and an adult of the family who managed it then. $away: the adult left since. @return array{0: User, 1: string, 2: Person} */
function pabFamily(bool $away): array
{
    $now = CarbonImmutable::now();
    [$holder, $adult] = [Person::factory()->create(), Person::factory()->create()];
    $group = FamilyGroup::factory()->create(['holder_user_id' => $holder->user_id]);
    FamilyMember::factory()->holder()->create(['family_group_id' => $group->id, 'person_id' => $holder->id, 'joined_at' => $now->subDays(50)]);
    FamilyMember::factory()->create(['family_group_id' => $group->id, 'person_id' => $adult->id, 'joined_at' => $now->subDays(50), 'left_at' => $away ? $now->subDays(2) : null]);
    $child = Person::factory()->dependant()->create(['created_by' => $holder->user_id]);
    FamilyMember::factory()->dependant()->create(['family_group_id' => $group->id, 'person_id' => $child->id, 'joined_at' => $now->subDays(40), 'left_at' => $now->subDays(5)]);
    DB::table('persons')->where('id', $child->id)->update(['deleted_at' => $now->subDays(5)]);

    return [User::query()->findOrFail($adult->user_id), $adult->id, $child];
}

/** One change, committed on the default connection of the moment. */
function pabChange(string $what, User $login, string $adultId, Person $child): void
{
    $now = CarbonImmutable::now();
    match ($what) {
        'the person is restored' => DB::transaction(function () use ($child): void {
            DB::table('persons')->where('id', $child->id)->update(['deleted_at' => null]);
            DB::table('family_members')->where('person_id', $child->id)->update(['left_at' => null]);
        }),
        'the person is erased' => DB::table('persons')->where('id', $child->id)->update(['erased_at' => $now]),
        'the deletion of the person is accepted' => DeletionFixtures::off($child, $login),
        'the manager loses the right' => DB::table('family_members')->where('person_id', $adultId)->update(['can_manage_dependants' => false]),
        'the manager leaves' => DB::table('family_members')->where('person_id', $adultId)->update(['left_at' => $now]),
        'the manager comes back' => DB::table('family_members')->insert([
            'family_group_id' => DB::table('family_members')->where('person_id', $adultId)->value('family_group_id'), 'person_id' => $adultId,
            'member_role' => 'adult', 'can_manage_dependants' => true, 'relationship' => 'spouse', 'joined_at' => $now,
        ]),
        'the login is locked' => DB::table('users')->where('id', $login->id)->update(['status' => 'locked']),
    };
}

it('gives a yes only when it is a yes after the change too', function (array $changes, string $before, string $between, string $after): void {
    [$login, $adultId, $child] = $this->pair->committed(fn (): array => pabFamily(away: $changes[0] === 'the manager comes back'));

    $answers = $this->pair->on(function () use ($changes, $login, $adultId, $child): array {
        $ask = fn (string $class): string => app()->build($class)->basis($login, $child->id, Scope::RemovedRecord)->value ?? 'nobody';
        $answers = ['before' => $ask(PersonAccessBefore::class), 'changed' => 0];
        DB::connection()->beforeExecuting(function (string $sql) use (&$answers, $changes, $login, $adultId, $child): void {
            // The second statement: the only one that begins with the question who managed the person at the removal.
            if ($answers['changed'] > 0 || ! str_starts_with(ltrim($sql), 'SELECT EXISTS') || ! str_contains($sql, 'then_in')) {
                return;
            }
            $asking = DB::getDefaultConnection();
            DB::setDefaultConnection(ACCESS_BETWEEN);
            try {
                foreach ($changes as $change) {
                    pabChange($change, $login, $adultId, $child);
                    $answers['changed']++;
                }
            } finally {
                DB::setDefaultConnection($asking);
            }
        });
        $answers['between'] = $ask(PersonAccess::class);
        $answers['after'] = $ask(PersonAccessBefore::class);

        return $answers;
    });

    expect($answers)->toBe(['before' => $before, 'changed' => count($changes), 'between' => $between, 'after' => $after]);
})->with([
    'the person is restored' => [['the person is restored'], 'family_manager', 'nobody', 'nobody'],
    'the person is erased' => [['the person is erased'], 'family_manager', 'nobody', 'nobody'],
    'the deletion of the person is accepted' => [['the deletion of the person is accepted'], 'family_manager', 'nobody', 'nobody'],
    'the manager loses the right' => [['the manager loses the right'], 'family_manager', 'nobody', 'nobody'],
    'the manager leaves' => [['the manager leaves'], 'family_manager', 'nobody', 'nobody'],
    'the login is locked' => [['the login is locked'], 'family_manager', 'nobody', 'nobody'],
    'the manager comes back' => [['the manager comes back'], 'nobody', 'family_manager', 'family_manager'],
    'the manager comes back and the login is locked' => [['the manager comes back', 'the login is locked'], 'nobody', 'nobody', 'nobody'],
    'the manager comes back and the deletion of the person is accepted' => [['the manager comes back', 'the deletion of the person is accepted'], 'nobody', 'nobody', 'nobody'],
]);
