<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Foundation\Support\AuthProblem;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PgSql\Connection;
use Tests\Support\FactorsFixtures;

/*
 * WP-07 group C races (plan-WP-07 decisions 28, 36, 38; R2, R16), at READ COMMITTED and REPEATABLE READ, with real
 * commits. Same two kinds of writer as FactorsRaceTest (flows-prefixed copies of its helpers; Pest helpers are global
 * functions, one name per suite):
 * - raw SQL on two connections (the WP-04 two-writer schedule): the database alone must hold the rule;
 * - real Actions in forked children, each on its own connection, released together at a barrier.
 * Fixtures are committed through flows_race_a; every row made is removed at the end by its UUIDv7 key (triggers off
 * for that cleanup session only).
 */

const FLOWS_RACE_CHILD = 'flows_race_child';

function flowsRacePdo(): PDO
{
    $default = config('database.default');
    config(['database.connections.flows_race_a' => config("database.connections.{$default}")]);
    DB::purge('flows_race_a');
    $pdo = DB::connection('flows_race_a')->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

function flowsRaceAsyncOpen(): Connection
{
    /** @var array{host: string, port: int|string, database: string, username: string, password: string|null} $config */
    $config = config('database.connections.flows_race_a');
    $value = fn (mixed $part): string => "'".addcslashes((string) $part, "'\\")."'";
    $connection = pg_connect(sprintf('host=%s port=%s dbname=%s user=%s password=%s connect_timeout=5',
        $value($config['host']), $value($config['port']), $value($config['database']), $value($config['username']),
        $value($config['password'] ?? '')), PGSQL_CONNECT_FORCE_NEW);
    if ($connection === false) {
        throw new RuntimeException('flowsRaceAsyncOpen: no connection');
    }

    return $connection;
}

/** @return array{rows: int, error: ?string} */
function flowsRaceAsyncCollect(Connection $connection): array
{
    $error = null;
    $rows = 0;
    while (($result = pg_get_result($connection)) !== false) {
        if ($error === null && pg_result_status($result) === PGSQL_FATAL_ERROR) {
            $error = pg_result_error($result);
        } elseif (pg_result_status($result) === PGSQL_TUPLES_OK) {
            $rows += pg_num_rows($result);
        }
    }

    return ['rows' => $rows, 'error' => $error];
}

function flowsRaceAsyncRun(Connection $connection, string $sql): ?string
{
    pg_send_query($connection, $sql);

    return flowsRaceAsyncCollect($connection)['error'];
}

/**
 * The second writer takes its snapshot first; the first writes and holds its locks; the second sends its statement
 * (it must wait inside PostgreSQL); the first commits; the second finishes.
 *
 * @return array{first: array{rows: int, error: ?string}, second: array{rows: int, error: ?string}, waited: bool}
 */
function flowsRaceTwoWriters(PDO $pdo, string $firstSql, string $secondSql, string $isolation): array
{
    $async = flowsRaceAsyncOpen();
    $pdo->exec("SET lock_timeout = '5s'");
    try {
        flowsRaceAsyncRun($async, "SET lock_timeout = '5s'");
        flowsRaceAsyncRun($async, "BEGIN ISOLATION LEVEL {$isolation}");
        flowsRaceAsyncRun($async, 'SELECT 1');

        $first = ['rows' => 0, 'error' => null];
        $pdo->beginTransaction();
        try {
            $pdo->exec("SET TRANSACTION ISOLATION LEVEL {$isolation}");
            $first['rows'] = count($pdo->query($firstSql)->fetchAll());
        } catch (PDOException $e) {
            $first['error'] = $e->getMessage();
            $pdo->rollBack();
        }

        pg_send_query($async, $secondSql);
        usleep(150_000);
        $waited = pg_connection_busy($async);

        if ($first['error'] === null) {
            try {
                $pdo->commit();
            } catch (PDOException $e) {
                $first['error'] = $e->getMessage();
            }
        }

        $second = flowsRaceAsyncCollect($async);
        if ($second['error'] === null) {
            $second['error'] = flowsRaceAsyncRun($async, 'COMMIT');
        } else {
            flowsRaceAsyncRun($async, 'ROLLBACK');
        }

        return ['first' => $first, 'second' => $second, 'waited' => $waited];
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $pdo->exec("SET lock_timeout = '0'");
        pg_close($async);
    }
}

/**
 * Runs $work in $count forked children at once, each on its own connection at $isolation: 'ok', the AuthProblem
 * code, or 'error: ...' per child, sorted.
 *
 * @param  Closure(int): mixed  $work
 * @return list<string>
 */
function flowsRaceParallel(int $count, string $isolation, Closure $work): array
{
    $config = config('database.connections.'.config('database.default'));
    $config['isolation_level'] = strtolower($isolation);
    config(['database.connections.'.FLOWS_RACE_CHILD => $config]);

    $children = [];
    for ($i = 0; $i < $count; $i++) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('flowsRaceParallel: no socket pair');
        }
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('flowsRaceParallel: fork failed');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            flowsRaceChild($pair[1], $i, $work);
        }
        fclose($pair[1]);
        $children[$pid] = $pair[0];
    }
    foreach ($children as $socket) {
        if (fread($socket, 5) !== 'ready') {
            throw new RuntimeException('flowsRaceParallel: a child did not get ready');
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
function flowsRaceChild(mixed $socket, int $number, Closure $work): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $result = 'error: no result';
    try {
        DB::setDefaultConnection(FLOWS_RACE_CHILD);
        DB::connection(FLOWS_RACE_CHILD)->statement("SET lock_timeout = '10s'");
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
function flowsRaceCommitted(Closure $make): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('flows_race_a');
    try {
        return DB::connection('flows_race_a')->transaction($make);
    } finally {
        DB::setDefaultConnection($default);
    }
}

function flowsRaceCleanupSince(PDO $pdo, string $marker): void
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
    // Tokens have bigint keys: those of the users just removed go by their owner.
    $pdo->exec('DELETE FROM personal_access_tokens p WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.id = p.tokenable_id)');
    $pdo->exec('SET session_replication_role = DEFAULT');
}

function flowsRaceValue(PDO $pdo, string $sql, array $params = []): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
}

/** A committed patient with a live app device session and its token: [user id, device session id, token id]. */
function flowsRaceDeviceWithToken(PDO $pdo): array
{
    $user = flowsRaceCommitted(fn (): User => User::factory()->withPhone('+88017'.random_int(10000000, 99999999))->create());
    $device = (string) Str::uuid7();
    $pdo->prepare("INSERT INTO device_sessions (id, user_id, app, platform, device_name, last_seen_at)
        VALUES (?, ?, 'patient_app', 'android', 'Phone', now())")->execute([$device, $user->id]);
    $pdo->prepare("INSERT INTO personal_access_tokens (tokenable_type, tokenable_id, name, token, abilities, device_session_id, created_at, updated_at)
        VALUES (?, ?, 'patient_app', ?, '[\"app:patient\"]', ?, now(), now())")->execute([User::class, $user->id, hash('sha256', Str::random(40)), $device]);
    $token = (int) flowsRaceValue($pdo, 'SELECT id FROM personal_access_tokens WHERE device_session_id = ?', [$device]);

    return [$user->id, $device, $token];
}

beforeEach(function (): void {
    // The marker first, from the real clock, then the clock frozen at the next whole second: every id the frozen clock
    // makes (the audit rows) then sorts after the marker and the cleanup removes it. Frozen at the start of the current
    // second, with the marker taken after it, those ids sorted before the marker and stayed behind.
    $this->marker = (string) Str::uuid7();
    TestClock::install(CarbonImmutable::now('UTC')->addSecond()->startOfSecond()->format('Y-m-d H:i:s'));
    $this->pdo = flowsRacePdo();
});

afterEach(function (): void {
    if ($this->pdo->inTransaction()) {
        $this->pdo->rollBack();
    }
    flowsRaceCleanupSince($this->pdo, $this->marker);
});

// The revoke statement of DeviceSessionRevoker (the device row and its tokens in one statement here) against the
// token's use (Sanctum's last_used_at write): in either order no token outlives its revoked device (R2).
$revoke = fn (string $device): string => "WITH s AS (UPDATE device_sessions SET revoked_at = now() WHERE id = '{$device}' AND revoked_at IS NULL RETURNING id)
    DELETE FROM personal_access_tokens WHERE device_session_id IN (SELECT id FROM s) RETURNING id";
$use = fn (int $token): string => "UPDATE personal_access_tokens SET last_used_at = now() WHERE id = {$token} RETURNING id";

it('SignIn: a token used while its device is revoked never survives the revoke (R2)', function (string $isolation) use ($revoke, $use): void {
    [, $device, $token] = flowsRaceDeviceWithToken($this->pdo);

    $outcome = flowsRaceTwoWriters($this->pdo, $revoke($device), $use($token), $isolation);

    expect($outcome['first']['rows'])->toBe(1)
        ->and($outcome['waited'])->toBeTrue()
        ->and($outcome['second']['rows'] === 0 || str_contains((string) $outcome['second']['error'], 'could not serialize'))->toBeTrue(json_encode($outcome))
        ->and((int) flowsRaceValue($this->pdo, 'SELECT count(*) FROM personal_access_tokens WHERE device_session_id = ?', [$device]))->toBe(0);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('SignIn: a revoke that waits for a token in use still deletes it (R2)', function (string $isolation) use ($revoke, $use): void {
    [, $device, $token] = flowsRaceDeviceWithToken($this->pdo);

    $outcome = flowsRaceTwoWriters($this->pdo, $use($token), $revoke($device), $isolation);

    expect($outcome['first']['rows'])->toBe(1)
        ->and($outcome['waited'])->toBeTrue();
    if ($outcome['second']['error'] !== null) {
        // REPEATABLE READ: the waiting revoke lost on serialization; the Action's DB::transaction($work, 2) runs it again.
        expect($outcome['second']['error'])->toContain('could not serialize');
        $this->pdo->query($revoke($device))->fetchAll();
    }
    expect((int) flowsRaceValue($this->pdo, 'SELECT count(*) FROM personal_access_tokens WHERE device_session_id = ?', [$device]))->toBe(0)
        ->and(flowsRaceValue($this->pdo, 'SELECT revoked_at IS NOT NULL FROM device_sessions WHERE id = ?', [$device]))->toBeTrue();
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('SignIn: two sign-ups of one number at once make exactly one patient account (decision 36)', function (string $isolation): void {
    $hash = Bytea::literal(BlindIndex::of(BlindIndex::PHONE, '+88017'.random_int(10000000, 99999999)));
    $insert = fn (): string => sprintf("INSERT INTO users (id, account_kind, phone_hash, phone_enc, status) VALUES ('%s', 'patient', '%s'::bytea, 'x', 'active') RETURNING id",
        (string) Str::uuid7(), $hash);

    $outcome = flowsRaceTwoWriters($this->pdo, $insert(), $insert(), $isolation);

    expect($outcome['first']['rows'])->toBe(1)
        ->and($outcome['waited'])->toBeTrue()
        ->and((string) $outcome['second']['error'])->toContain('users_phone_hash_kind_unique')
        ->and((int) flowsRaceValue($this->pdo, "SELECT count(*) FROM users WHERE phone_hash = ?::bytea AND account_kind = 'patient'", [$hash]))->toBe(1);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('SignIn: two admins locking each other at once leave one admin active (R16)', function (string $isolation): void {
    $committedCatalogue = (int) flowsRaceValue($this->pdo, 'SELECT count(*) FROM setting_definitions') === 0;
    if ($committedCatalogue) {
        flowsRaceCommitted(fn () => (new SettingDefinitionSeeder)->run());
        $pdo = $this->pdo;
        $this->beforeApplicationDestroyed(fn () => $pdo->exec('DELETE FROM setting_definitions'));
    }
    $admins = flowsRaceCommitted(fn (): array => [FactorsFixtures::user(['ADM']), FactorsFixtures::user(['ADM'])]);
    $ids = [$admins[0]->id, $admins[1]->id];

    $results = flowsRaceParallel(2, $isolation, function (int $child) use ($ids): void {
        $actor = User::query()->findOrFail($ids[$child]);
        app(LockAccount::class)->handle($actor, $ids[1 - $child], 'Race test');
    });

    $active = (int) flowsRaceValue($this->pdo, "SELECT count(*) FROM users WHERE id IN (?, ?) AND status = 'active'", $ids);
    expect($results)->toBe(['last_admin', 'ok'], json_encode($results))
        ->and($active)->toBe(1);
})->with(['READ COMMITTED', 'REPEATABLE READ']);
