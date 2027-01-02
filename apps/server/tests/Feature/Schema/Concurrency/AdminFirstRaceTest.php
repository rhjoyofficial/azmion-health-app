<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\RaceTurn;

/*
 * The race of admin:first (plan-WP-25): two people make the first admin at the same moment, at READ COMMITTED and REPEATABLE READ, with
 * real commits in forked children. The order is set by RaceTurn. The harness is the one of AdminGrantApprovalRaceTest, copied with its
 * own prefix (Pest helpers are global functions). Every row made is removed at the end by its UUIDv7 key.
 */

const ADMIN_FIRST_RACE_CHILD = 'admin_first_race_child';

function adminFirstRacePdo(): PDO
{
    $default = config('database.default');
    config(['database.connections.admin_first_race_a' => config("database.connections.{$default}")]);
    DB::purge('admin_first_race_a');
    $pdo = DB::connection('admin_first_race_a')->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

/**
 * Runs $work in $count forked children at once, each on its own connection at $isolation: 'ok', the refusal code
 * (any exception with a `problem` code), or 'error: ...' per child, sorted.
 *
 * @param  Closure(int): mixed  $work
 * @return list<string>
 */
function adminFirstRaceParallel(int $count, string $isolation, Closure $work): array
{
    $config = config('database.connections.'.config('database.default'));
    $config['isolation_level'] = strtolower($isolation);
    config(['database.connections.'.ADMIN_FIRST_RACE_CHILD => $config]);

    $children = [];
    for ($i = 0; $i < $count; $i++) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('adminFirstRaceParallel: no socket pair');
        }
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('adminFirstRaceParallel: fork failed');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            adminFirstRaceChild($pair[1], $i, $work);
        }
        fclose($pair[1]);
        $children[$pid] = $pair[0];
    }
    foreach ($children as $socket) {
        if (fread($socket, 5) !== 'ready') {
            throw new RuntimeException('adminFirstRaceParallel: a child did not get ready');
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
function adminFirstRaceChild(mixed $socket, int $number, Closure $work): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $result = 'error: no result';
    try {
        DB::setDefaultConnection(ADMIN_FIRST_RACE_CHILD);
        DB::connection(ADMIN_FIRST_RACE_CHILD)->statement("SET lock_timeout = '10s'");
        fwrite($socket, 'ready');
        fread($socket, 1);
        try {
            $work($number);
            $result = 'ok';
        } catch (Throwable $e) {
            $result = match (true) {
                property_exists($e, 'problem') && is_string($e->problem) => $e->problem,
                default => 'error: '.$e::class.': '.str_replace("\n", ' ', $e->getMessage()),
            };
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
function adminFirstRaceCommitted(Closure $make): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('admin_first_race_a');
    try {
        return DB::connection('admin_first_race_a')->transaction($make);
    } finally {
        DB::setDefaultConnection($default);
    }
}

function adminFirstRaceCleanupSince(PDO $pdo, string $marker): void
{
    $pdo->exec("SET lock_timeout = '0'");
    $pdo->exec('SET session_replication_role = replica');
    $pdo->prepare('DELETE FROM role_permissions WHERE role_id >= ?::uuid OR permission_id >= ?::uuid')->execute([$marker, $marker]);
    $query = $pdo->query("SELECT c.relname FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.atttypid = 'uuid'::regtype
        WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition");
    if ($query === false) {
        throw new RuntimeException('adminFirstRaceCleanupSince: the table list did not come back');
    }
    $tables = $query->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        $pdo->prepare("DELETE FROM \"{$table}\" WHERE id >= ?::uuid")->execute([$marker]);
    }
    $pdo->prepare('DELETE FROM staff_profiles WHERE user_id >= ?::uuid')->execute([$marker]);
    $pdo->exec('DELETE FROM personal_access_tokens p WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.id = p.tokenable_id)');
    $pdo->exec('SET session_replication_role = DEFAULT');
}

/** @param  list<mixed>  $params */
function adminFirstRaceValue(PDO $pdo, string $sql, array $params = []): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
}

beforeEach(function (): void {
    // The marker first, from the real clock, then the clock frozen at the next whole second: every id the frozen clock
    // makes (the audit rows) then sorts after the marker and the cleanup removes it. Frozen at the start of the current
    // second, with the marker taken after it, those ids sorted before the marker and stayed behind.
    $this->marker = (string) Str::uuid7();
    TestClock::install(CarbonImmutable::now('UTC')->addSecond()->startOfSecond()->format('Y-m-d H:i:s'));
    $this->pdo = adminFirstRacePdo();
    $this->turn = RaceTurn::path();
    // The Actions read settings and the catalogue on their own connections: commit both for the test, delete them after
    // the test transaction has rolled back.
    if ((int) adminFirstRaceValue($this->pdo, 'SELECT count(*) FROM setting_definitions') === 0) {
        adminFirstRaceCommitted(fn () => (new SettingDefinitionSeeder)->run());
        $pdo = $this->pdo;
        $this->beforeApplicationDestroyed(fn () => $pdo->exec('DELETE FROM setting_definitions'));
    }
    if ((int) adminFirstRaceValue($this->pdo, 'SELECT count(*) FROM permissions') === 0) {
        adminFirstRaceCommitted(fn () => (new PermissionCatalogueSeeder)->run());
    }
});

afterEach(function (): void {
    RaceTurn::cleanUp($this->turn);
    if ($this->pdo->inTransaction()) {
        $this->pdo->rollBack();
    }
    adminFirstRaceCleanupSince($this->pdo, $this->marker);
});

it('makes one admin when two first admins are made at the same moment', function (string $isolation): void {
    $turn = $this->turn;

    $results = adminFirstRaceParallel(2, $isolation, function (int $child) use ($turn): void {
        $run = function (string $phone): void {
            if (Artisan::call('admin:first', ['phone' => $phone, 'name' => 'Race Admin', '--reason' => 'The race of two first admins', '--do' => true]) !== 0) {
                throw new RuntimeException(Artisan::output());
            }
        };
        if ($child === 0) {
            // The first one holds its locks for a while after its write; the other looks, sees no admin yet and waits at the lock.
            DB::transaction(function () use ($run, $turn): void {
                $run('01712345678');
                RaceTurn::signal($turn);
                usleep(400_000);
            });

            return;
        }
        RaceTurn::await($turn);
        $run('01812345678');
    });

    expect($results[1])->toBe('ok', (string) json_encode($results))
        ->and($results[0])->toContain('NOT DONE')->toContain('admin:back')
        ->and((int) adminFirstRaceValue($this->pdo, "SELECT count(*) FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE r.code = 'ADM'"))->toBe(1)
        ->and((int) adminFirstRaceValue($this->pdo, 'SELECT count(*) FROM users WHERE id >= ?::uuid', [$this->marker]))->toBe(1)
        ->and((int) adminFirstRaceValue($this->pdo, "SELECT count(*) FROM audit_logs WHERE action = 'account.first_admin_made' AND id >= ?::uuid", [$this->marker]))->toBe(1);
})->with(['READ COMMITTED', 'REPEATABLE READ']);
