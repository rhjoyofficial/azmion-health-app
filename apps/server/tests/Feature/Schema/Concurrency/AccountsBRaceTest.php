<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Actions\Access\GrantAccess;
use App\Modules\Accounts\Actions\Access\HideItem;
use App\Modules\Accounts\Actions\Access\SetSharing;
use App\Modules\Accounts\Actions\Access\UnhideItem;
use App\Modules\Accounts\Actions\Family\RemoveFamilyAdult;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Accounts\Support\AccessLock;
use App\Modules\Accounts\Support\AccountPermissions;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\Scope;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\RaceTurn;

/*
 * The races of WP-08 group B (plan-WP-08 decisions 8 and 17): one live scope per source, and a save of the sharing page
 * against another save, against a removal from the family, and a hide against a hide. The real Actions in forked children,
 * each on its own connection, with real commits, at READ COMMITTED and REPEATABLE READ. The first child holds its open
 * transaction when the second one starts (RaceTurn). The pattern and the helpers of AccountsRaceTest, copied under the
 * prefix accountsBRace: a parallel process may not have loaded that file.
 */

const ACCOUNTS_B_RACE_LEVELS = ['READ COMMITTED', 'REPEATABLE READ'];

const ACCOUNTS_B_RACE_MAIN = 'accounts_b_race_main';

const ACCOUNTS_B_RACE_CHILD = 'accounts_b_race_child';

/** Runs $make in a committed transaction, with the factories writing there. */
function accountsBRaceCommitted(Closure $make): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection(ACCOUNTS_B_RACE_MAIN);
    try {
        return DB::connection(ACCOUNTS_B_RACE_MAIN)->transaction($make);
    } finally {
        DB::setDefaultConnection($default);
    }
}

/** @param  list<mixed>  $params */
function accountsBRaceCount(string $sql, array $params): int
{
    return (int) DB::connection(ACCOUNTS_B_RACE_MAIN)->scalar($sql, $params);
}

/** Removes every committed row from the marker on, triggers off for this session only. */
function accountsBRaceCleanup(PDO $pdo, string $marker): void
{
    $pdo->exec("SET lock_timeout = '0'");
    $pdo->exec('SET session_replication_role = replica');
    $tables = $pdo->query("SELECT c.relname FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.atttypid = 'uuid'::regtype
        WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        $pdo->prepare("DELETE FROM \"{$table}\" WHERE id >= ?::uuid")->execute([$marker]);
    }
    $pdo->exec('SET session_replication_role = DEFAULT');
}

/**
 * $first writes inside an open transaction, then $second starts; the first commits 0.7 seconds later.
 *
 * @return array{0: string, 1: string} what each child answered
 */
function accountsBRaceSecondWaits(string $isolation, Closure $first, Closure $second): array
{
    $config = config('database.connections.'.config('database.default'));
    $config['isolation_level'] = strtolower($isolation);
    config(['database.connections.'.ACCOUNTS_B_RACE_CHILD => $config]);
    $turn = RaceTurn::path();
    $works = [
        fn () => DB::transaction(function () use ($first, $turn): void {
            $first();
            RaceTurn::signal($turn);
            usleep(700_000);
        }),
        function () use ($second, $turn): void {
            // Loading the classes takes longer than the first child waits: before the turn, not inside it.
            array_map(app(...), [SetSharing::class, HideItem::class, UnhideItem::class, RemoveFamilyAdult::class, GrantAccess::class]);
            RaceTurn::await($turn);
            $second();
        },
    ];

    $children = [];
    foreach ($works as $work) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = $pair === false ? -1 : pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('accountsBRaceSecondWaits: no child');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            accountsBRaceChild($pair[1], $work);
        }
        fclose($pair[1]);
        $children[$pid] = $pair[0];
    }
    $answers = [];
    foreach ($children as $pid => $socket) {
        $answers[] = trim((string) stream_get_contents($socket));
        fclose($socket);
        pcntl_waitpid($pid, $status);
    }
    RaceTurn::cleanUp($turn);

    return [$answers[0], $answers[1]];
}

/** The child side: never returns. Keeps every inherited PDO alive (closing one would end the parent's session). */
function accountsBRaceChild(mixed $socket, Closure $work): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $answer = 'error: no result';
    try {
        DB::setDefaultConnection(ACCOUNTS_B_RACE_CHILD);
        DB::connection(ACCOUNTS_B_RACE_CHILD)->statement("SET lock_timeout = '10s'");
        app()->forgetScopedInstances();
        app()->instance(StepUpGate::class, new class implements StepUpGate
        {
            public function isFresh(): bool
            {
                return true;
            }
        });
        $work();
        $answer = 'ok';
    } catch (StaleWrite) {
        $answer = 'stale';
    } catch (AccountsProblem $problem) {
        $answer = $problem->problem;
    } catch (NotFoundHttpException) {
        $answer = 'not_found';
    } catch (Throwable $e) {
        $answer = 'error: '.$e::class.': '.str_replace("\n", ' ', $e->getMessage()).' at '.$e->getFile().':'.$e->getLine();
    } finally {
        fwrite($socket, $answer);
        fflush($socket);
        posix_kill(posix_getpid(), SIGKILL);
    }
    exit(1); // not reached
}

/**
 * Karim holds a family with the adult Salma, who may see these scopes of his record.
 *
 * @param  list<string>  $shared
 * @return array{karim: User, person: string, salma: string, group: string, member: string}
 */
function accountsBRaceFamily(array $shared): array
{
    return accountsBRaceCommitted(function () use ($shared): array {
        [$karim, $salma] = User::factory()->count(2)->create()->all();
        $person = Person::factory()->create(['user_id' => $karim->id]);
        $group = FamilyGroup::factory()->create();
        FamilyMember::factory()->holder()->create(['family_group_id' => $group->id, 'person_id' => $person->id]);
        $member = FamilyMember::factory()->adult()->create(['family_group_id' => $group->id, 'person_id' => Person::factory()->create(['user_id' => $salma->id])->id]);
        foreach ($shared as $scope) {
            AccessGrant::factory()->create(['person_id' => $person->id, 'grantee_type' => 'user', 'grantee_id' => $salma->id, 'scope' => $scope, 'granted_by' => $karim->id]);
        }

        return ['karim' => $karim, 'person' => $person->id, 'salma' => $salma->id, 'group' => $group->id, 'member' => $member->id];
    });
}

/** @return list<string> the scopes Salma has now, as committed */
function accountsBRaceLive(string $person): array
{
    return DB::connection(ACCOUNTS_B_RACE_MAIN)->table('access_grants')->where('person_id', $person)->whereNull('revoked_at')->orderBy('scope')->pluck('scope')->all();
}

/** The version a page opened now would carry. */
function accountsBRaceVersion(string $person): string
{
    return ETag::ofSet('person_sharing', DB::connection(ACCOUNTS_B_RACE_MAIN)->table('access_grants')->where('person_id', $person)->whereNull('revoked_at')->pluck('id')->all());
}

/** @param  array{karim: User, person: string, salma: string}  $family @param list<string> $scopes */
function accountsBRaceSave(array $family, array $scopes, string $version): Closure
{
    return fn () => app(SetSharing::class)->handle($family['karim'], $family['person'], [$family['salma'] => $scopes], $version);
}

beforeEach(function (): void {
    $this->marker = (string) Str::uuid7();
    TestClock::install(CarbonImmutable::now('UTC')->addSecond()->startOfSecond()->format('Y-m-d H:i:s'));
    config(['database.connections.'.ACCOUNTS_B_RACE_MAIN => config('database.connections.'.config('database.default'))]);
    DB::purge(ACCOUNTS_B_RACE_MAIN);
    accountsBRaceCommitted(function (): void {
        (new SettingDefinitionSeeder)->run();
        (new NotificationTemplateSeeder)->run();
    });
    // Its key is no uuid, so the marker cleanup does not find it; after the test's own transaction has rolled back.
    $pdo = DB::connection(ACCOUNTS_B_RACE_MAIN)->getPdo();
    $this->beforeApplicationDestroyed(fn () => $pdo->exec('DELETE FROM setting_definitions'));
});

afterEach(function (): void {
    accountsBRaceCleanup(DB::connection(ACCOUNTS_B_RACE_MAIN)->getPdo(), $this->marker);
});

it('one live scope per source: two writers of one grant, one row', function (string $isolation): void {
    $family = accountsBRaceFamily([]);
    $grant = fn () => app(GrantAccess::class)->handle($family['karim'], $family['person'], 'family_share', 'user', $family['salma'], Scope::Bookings);

    [$first, $second] = accountsBRaceSecondWaits($isolation, $grant, $grant);

    expect($first)->toBe('ok')
        ->and($second)->toContain('access_grants_live_scope_unique')
        ->and(accountsBRaceLive($family['person']))->toBe(['bookings']);
})->with(ACCOUNTS_B_RACE_LEVELS);

it('two saves from two open pages: the second is told that its page is old', function (string $isolation): void {
    $family = accountsBRaceFamily(['profile']);
    $version = accountsBRaceVersion($family['person']);

    $answers = accountsBRaceSecondWaits($isolation,
        accountsBRaceSave($family, ['profile', 'bookings'], $version), accountsBRaceSave($family, ['profile', 'bookings', 'payments'], $version));

    expect($answers)->toBe(['ok', 'stale'])->and(accountsBRaceLive($family['person']))->toBe(['bookings', 'profile']);
})->with(ACCOUNTS_B_RACE_LEVELS);

it('a stale save against a revoke: the scope stays revoked', function (string $isolation): void {
    $family = accountsBRaceFamily(['profile', 'payments']);
    $version = accountsBRaceVersion($family['person']);

    $answers = accountsBRaceSecondWaits($isolation,
        accountsBRaceSave($family, ['profile'], $version), accountsBRaceSave($family, ['profile', 'payments', 'consults'], $version));

    expect($answers)->toBe(['ok', 'stale'])->and(accountsBRaceLive($family['person']))->toBe(['profile']);
})->with(ACCOUNTS_B_RACE_LEVELS);

it('a save against the removal of the adult: nothing is left open to somebody who is out of the family', function (string $isolation): void {
    $family = accountsBRaceFamily([]);
    $version = accountsBRaceVersion($family['person']);

    $answers = accountsBRaceSecondWaits($isolation,
        fn () => app(RemoveFamilyAdult::class)->handle($family['karim'], $family['group'], $family['member']), accountsBRaceSave($family, ['profile'], $version));

    expect($answers)->toBe(['ok', 'scope_not_offered'])->and(accountsBRaceLive($family['person']))->toBe([]);
})->with(ACCOUNTS_B_RACE_LEVELS);

it('a manager who is being removed cannot save the sharing, hide or show again: not found, and nothing written', function (string $what, bool $removed, string $isolation): void {
    [$karim, $rafiq, $child, $salma, $group, $member, $rule] = accountsBRaceCommitted(function (): array {
        [$karim, $rafiq, $salma] = User::factory()->count(3)->create()->all();
        $group = FamilyGroup::factory()->create();
        FamilyMember::factory()->holder()->create(['family_group_id' => $group->id, 'person_id' => Person::factory()->create(['user_id' => $karim->id])->id]);
        $member = FamilyMember::factory()->adult()->create(['family_group_id' => $group->id, 'person_id' => Person::factory()->create(['user_id' => $rafiq->id])->id, 'can_manage_dependants' => true]);
        FamilyMember::factory()->adult()->create(['family_group_id' => $group->id, 'person_id' => Person::factory()->create(['user_id' => $salma->id])->id, 'can_manage_dependants' => false]);
        $child = Person::factory()->dependant()->create(['created_by' => $karim->id])->id;
        FamilyMember::factory()->dependant()->create(['family_group_id' => $group->id, 'person_id' => $child]);
        $rule = PrivacyRule::factory()->create(['person_id' => $child, 'item_type' => 'consult', 'hidden_from_user_id' => null]);

        return [$karim, $rafiq, $child, $salma->id, $group->id, $member->id, $rule->id];
    });
    $version = accountsBRaceVersion($child);
    $work = [
        'save' => fn () => app(SetSharing::class)->handle($rafiq, $child, [$salma => ['profile']], $version),
        'hide' => fn () => app(HideItem::class)->handle($rafiq, $child, 'consult', strtolower((string) Str::uuid7())),
        'show again' => fn () => app(UnhideItem::class)->handle($rafiq, $child, $rule),
    ][$what];

    $answers = accountsBRaceSecondWaits($isolation,
        fn () => $removed ? app(RemoveFamilyAdult::class)->handle($karim, $group, $member) : null,
        function () use ($work): void {
            // The race is about the basis; the permission has its own tests (SecurityRoundRolesTest) and no catalogue here.
            app()->instance(PermissionLookup::class, new class implements PermissionLookup
            {
                public function permissionsFor(User $user): array
                {
                    return [AccountPermissions::ACTING_FOR];
                }
            });
            $work();
        });

    // With the manager still there the same call passes, so the refusal is the removal's and not the fixture's.
    $wrote = fn (string $action): int => $what === $action && ! $removed ? 1 : 0;
    expect($answers)->toBe(['ok', $removed ? 'not_found' : 'ok'])
        ->and(accountsBRaceLive($child))->toBe($wrote('save') === 1 ? ['profile'] : [])
        ->and(accountsBRaceCount('SELECT count(*) FROM privacy_rules WHERE person_id = ?', [$child]))->toBe(1 + $wrote('hide') - $wrote('show again'))
        ->and(accountsBRaceCount("SELECT count(*) FROM audit_logs WHERE acting_for_person_id = ? AND action ~ '^(sharing|access_grant|privacy_rule)'", [$child]))->toBe(match (true) {
            $removed => 0, $what === 'save' => 2, default => 1,
        });
})->with(['save', 'hide', 'show again'])->with(['the manager is removed' => [true], 'the manager stays' => [false]])->with(ACCOUNTS_B_RACE_LEVELS);

/**
 * Takes the AccessLock of $person on a connection of its own; whenever it has read the families of the person, $join runs
 * and commits on another one, as somebody who joins a family in that instant. Then $held is asked while the locks are held.
 */
function accountsBRaceLockWhile(string $person, Closure $join, Closure $held): void
{
    $default = DB::getDefaultConnection();
    config(['database.connections.'.ACCOUNTS_B_RACE_CHILD => config('database.connections.'.$default)]);
    DB::purge(ACCOUNTS_B_RACE_CHILD);
    DB::connection(ACCOUNTS_B_RACE_CHILD)->listen(function (QueryExecuted $query) use ($join): void {
        if ($query->connectionName === ACCOUNTS_B_RACE_CHILD && preg_match('/^select .* from "family_members"/', $query->sql) === 1) {
            $join();
        }
    });
    DB::setDefaultConnection(ACCOUNTS_B_RACE_CHILD);
    try {
        DB::statement("SET lock_timeout = '10s'");
        DB::transaction(function () use ($person, $held): void {
            app(AccessLock::class)->person($person);
            $held();
        });
    } finally {
        DB::setDefaultConnection($default);
        DB::purge(ACCOUNTS_B_RACE_CHILD);
    }
}

/** A committed family $person joins as an adult. @return string the group id */
function accountsBRaceJoin(string $person): string
{
    return accountsBRaceCommitted(function () use ($person): string {
        // Both sessions live in this process: a lock that is waited for would never come free.
        DB::statement("SET LOCAL lock_timeout = '5s'");
        $group = FamilyGroup::factory()->create();
        FamilyMember::factory()->holder()->create(['family_group_id' => $group->id, 'person_id' => Person::factory()->create(['user_id' => User::factory()->create()->id])->id]);
        FamilyMember::factory()->adult()->create(['family_group_id' => $group->id, 'person_id' => $person]);

        return $group->id;
    });
}

/** Whether another session holds the row of this family now. */
function accountsBRaceHeld(string $group): bool
{
    try {
        DB::connection(ACCOUNTS_B_RACE_MAIN)->transaction(fn () => DB::connection(ACCOUNTS_B_RACE_MAIN)->select('SELECT 1 FROM family_groups WHERE id = ? FOR NO KEY UPDATE NOWAIT', [$group]));

        return false;
    } catch (QueryException $e) {
        return $e->getCode() === '55P03' ? true : throw $e;
    }
}

it('holds every family of the person, also one they joined while the locks were taken', function (): void {
    $family = accountsBRaceFamily([]);
    $joined = null;
    $held = null;

    accountsBRaceLockWhile($family['person'],
        function () use ($family, &$joined): void {
            $joined ??= accountsBRaceJoin($family['person']);
        },
        function () use ($family, &$joined, &$held): void {
            $held = [accountsBRaceHeld($family['group']), accountsBRaceHeld((string) $joined)];
        });

    expect($held)->toBe([true, true])->and(accountsBRaceHeld((string) $joined))->toBeFalse();
});

it('gives up after a few starts when the families change every time, holding nothing and answering that the page is old', function (): void {
    $family = accountsBRaceFamily([]);
    $joins = 0;
    $ran = false;

    // No arrow function here: it would count on a copy of $joins.
    $attempt = function () use ($family, &$joins, &$ran): void {
        accountsBRaceLockWhile($family['person'],
            function () use ($family, &$joins): void {
                throw_if(++$joins > 20, RuntimeException::class, 'it never gives up');
                accountsBRaceJoin($family['person']);
            },
            function () use (&$ran): void {
                $ran = true;
            });
    };

    expect($attempt)->toThrow(StaleWrite::class);

    expect($ran)->toBeFalse()->and($joins)->toBeGreaterThan(2)->and(accountsBRaceHeld($family['group']))->toBeFalse();
});

it('two hides of one item of a person without a family: one rule, and both are told it is hidden', function (string $isolation): void {
    [$user, $person] = accountsBRaceCommitted(function (): array {
        $user = User::factory()->create();

        return [$user, Person::factory()->create(['user_id' => $user->id])->id];
    });
    $itemId = strtolower((string) Str::uuid7());
    $hide = fn () => app(HideItem::class)->handle($user, $person, 'consult', $itemId);

    $answers = accountsBRaceSecondWaits($isolation, $hide, $hide);

    expect($answers)->toBe(['ok', 'ok'])
        ->and(accountsBRaceCount('SELECT count(*) FROM privacy_rules WHERE person_id = ?', [$person]))->toBe(1);
})->with(ACCOUNTS_B_RACE_LEVELS);
