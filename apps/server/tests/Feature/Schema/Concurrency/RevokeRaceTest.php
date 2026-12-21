<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Foundation\Actions\RevokeRole;
use App\Modules\Foundation\Support\AuthProblem;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FactorsFixtures;

/*
 * The last-admin rule of RevokeRole under concurrency (verifier round 1, finding 6), at READ COMMITTED and REPEATABLE
 * READ, with real commits: the real Actions in forked children, each on its own connection, released together at a
 * barrier (the FlowsRaceTest pattern; revokeRace-prefixed copies of its helpers, Pest helpers being global functions).
 * RevokeRole of ADM takes the row locks of every active-ADM holder in id order (no-op UPDATEs), as LockAccount does
 * (C4), so the second of two revokes waits, then counts the first one's result. Fixtures are committed through
 * revoke_race_a; every row made is removed at the end by its UUIDv7 key (triggers off for that cleanup session only).
 */

const REVOKE_RACE_CHILD = 'revoke_race_child';

function revokeRacePdo(): PDO
{
    $default = config('database.default');
    config(['database.connections.revoke_race_a' => config("database.connections.{$default}")]);
    DB::purge('revoke_race_a');
    $pdo = DB::connection('revoke_race_a')->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

/**
 * Runs $work in $count forked children at once, each on its own connection at $isolation: 'ok', the AuthProblem
 * code, or 'error: ...' per child, sorted.
 *
 * @param  Closure(int): mixed  $work
 * @return list<string>
 */
function revokeRaceParallel(int $count, string $isolation, Closure $work): array
{
    $config = config('database.connections.'.config('database.default'));
    $config['isolation_level'] = strtolower($isolation);
    config(['database.connections.'.REVOKE_RACE_CHILD => $config]);

    $children = [];
    for ($i = 0; $i < $count; $i++) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('revokeRaceParallel: no socket pair');
        }
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('revokeRaceParallel: fork failed');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            revokeRaceChild($pair[1], $i, $work);
        }
        fclose($pair[1]);
        $children[$pid] = $pair[0];
    }
    foreach ($children as $socket) {
        if (fread($socket, 5) !== 'ready') {
            throw new RuntimeException('revokeRaceParallel: a child did not get ready');
        }
    }
    foreach ($children as $socket) {
        fwrite($socket, 'g');
    }

    $results = [];
    foreach ($children as $pid => $socket) {
        $results[] = trim((string) stream_get_contents($socket));
        fclose($socket);
        pcntl_waitpid($pid, $status);
    }
    sort($results);

    return $results;
}

/** The child side: never returns. Keeps every inherited PDO alive (closing one would end the parent's session). */
function revokeRaceChild(mixed $socket, int $number, Closure $work): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $result = 'error: no result';
    try {
        DB::setDefaultConnection(REVOKE_RACE_CHILD);
        DB::connection(REVOKE_RACE_CHILD)->statement("SET lock_timeout = '10s'");
        fwrite($socket, 'ready');
        fread($socket, 1);
        try {
            $work($number);
            $result = 'ok';
        } catch (AuthProblem $problem) {
            $result = $problem->problem;
        } catch (Throwable $e) {
            $result = 'error: '.$e::class.': '.str_replace("\n", ' ', $e->getMessage());
        }
    } catch (Throwable $e) {
        $result = 'error: setup: '.$e->getMessage();
    } finally {
        fwrite($socket, $result);
        fflush($socket);
        posix_kill(posix_getpid(), SIGKILL);
    }
    exit(1); // not reached
}

/**
 * @template T
 *
 * @param  Closure(): T  $make
 * @return T
 */
function revokeRaceCommitted(Closure $make): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('revoke_race_a');
    try {
        return DB::connection('revoke_race_a')->transaction($make);
    } finally {
        DB::setDefaultConnection($default);
    }
}

function revokeRaceCleanupSince(PDO $pdo, string $marker): void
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
    $pdo->exec('DELETE FROM personal_access_tokens p WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.id = p.tokenable_id)');
    $pdo->exec('SET session_replication_role = DEFAULT');
}

function revokeRaceValue(PDO $pdo, string $sql, array $params = []): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
}

/** Active users holding an active ADM grant, among $ids. */
function revokeRaceActiveAdmins(PDO $pdo, array $ids): int
{
    return (int) revokeRaceValue($pdo, "SELECT count(DISTINCT u.id) FROM users u
        JOIN user_roles ur ON ur.user_id = u.id AND ur.revoked_at IS NULL
        JOIN roles r ON r.id = ur.role_id AND r.code = 'ADM'
        WHERE u.status = 'active' AND u.id IN (?, ?)", $ids);
}

/** Two committed active admins (the only ones: nothing else is committed in the test database). @return list<string> */
function revokeRaceTwoAdmins(): array
{
    $admins = revokeRaceCommitted(fn (): array => [FactorsFixtures::user(['ADM']), FactorsFixtures::user(['ADM'])]);

    return [$admins[0]->id, $admins[1]->id];
}

beforeEach(function (): void {
    // The marker first, from the real clock, then the clock frozen at the next whole second: every id the frozen clock
    // makes (the audit rows) then sorts after the marker and the cleanup removes it. Frozen at the start of the current
    // second, with the marker taken after it, those ids sorted before the marker and stayed behind.
    $this->marker = (string) Str::uuid7();
    TestClock::install(CarbonImmutable::now('UTC')->addSecond()->startOfSecond()->format('Y-m-d H:i:s'));
    $this->pdo = revokeRacePdo();
    // The Actions read settings on their own connections: commit the catalogue for the test, delete it after the test
    // transaction has rolled back.
    if ((int) revokeRaceValue($this->pdo, 'SELECT count(*) FROM setting_definitions') === 0) {
        revokeRaceCommitted(fn () => (new SettingDefinitionSeeder)->run());
        $pdo = $this->pdo;
        $this->beforeApplicationDestroyed(fn () => $pdo->exec('DELETE FROM setting_definitions'));
    }
});

afterEach(function (): void {
    if ($this->pdo->inTransaction()) {
        $this->pdo->rollBack();
    }
    revokeRaceCleanupSince($this->pdo, $this->marker);
});

it('SignIn: two revokes of ADM from the last two admins at once leave one admin (R16)', function (string $isolation): void {
    $ids = revokeRaceTwoAdmins();

    $results = revokeRaceParallel(2, $isolation, function (int $child) use ($ids): void {
        app(RevokeRole::class)->handle(User::query()->findOrFail($ids[$child]), 'ADM');
    });

    expect($results)->toBe(['last_admin', 'ok'], json_encode($results))
        ->and(revokeRaceActiveAdmins($this->pdo, $ids))->toBe(1);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('SignIn: a revoke of ADM and a lock of the other admin at once leave one admin (R16)', function (string $isolation): void {
    $ids = revokeRaceTwoAdmins();

    $results = revokeRaceParallel(2, $isolation, function (int $child) use ($ids): void {
        if ($child === 0) {
            app(RevokeRole::class)->handle(User::query()->findOrFail($ids[0]), 'ADM');
        } else {
            app(LockAccount::class)->handle(User::query()->findOrFail($ids[0]), $ids[1], 'Race test');
        }
    });

    // Exactly one wins. The lock may also lose at its first check (404 not_found: its actor is no admin any more).
    expect($results)->toHaveCount(2)
        ->and(array_count_values($results)['ok'] ?? 0)->toBe(1, json_encode($results))
        ->and(array_values(array_diff($results, ['ok'])))->toBeIn([['last_admin'], ['not_found']])
        ->and(revokeRaceActiveAdmins($this->pdo, $ids))->toBe(1);
})->with(['READ COMMITTED', 'REPEATABLE READ']);
