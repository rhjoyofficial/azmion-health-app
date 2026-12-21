<?php

declare(strict_types=1);

use App\Core\Notify\Notifier;
use App\Core\Notify\TemplateNotFound;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Foundation\Actions\GrantRole;
use App\Modules\Foundation\Actions\VerifyPin;
use App\Modules\Foundation\Actions\VerifySecondStep;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\RecoveryCodes;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PgSql\Connection;
use Tests\Support\FactorsFixtures;

/*
 * WP-07 group B races (plan-WP-07 decisions 12, 13, 14, 17, 19; R5, R17, R26), at READ COMMITTED and REPEATABLE READ,
 * with real commits.
 *
 * Two kinds of writer:
 * - Real Actions in parallel: the test forks child processes (pcntl), each with its OWN database connection
 *   (default connection switched to a fresh one; the inherited sockets are never touched or closed, and the child
 *   ends with SIGKILL so no destructor runs). The children wait at a barrier, then all call the Action at once.
 *   These prove the Actions: the no-op UPDATE of the user row makes the second check wait for the first, and at
 *   REPEATABLE READ the waiter's serialization failure is retried once by DB::transaction($work, 2).
 * - Raw SQL on two connections (the WP-04 two-writer schedule, factors-prefixed copies of the perks helpers): a
 *   buggy or hostile writer that skips the Action. These prove the database alone holds R17 (the a_user_lock_*
 *   triggers serialize, the deferred foundation_two_step_role_check refuses).
 *
 * Fixtures are committed through factors_race_a; every row made is removed at the end by its UUIDv7 key (triggers off
 * for that cleanup session only). The setting catalogue is committed for the test and removed after it; values the
 * children read with int()/json() come from the settings cache, warmed before the fork.
 */

const FACTORS_RACE_CHILD = 'factors_race_child';

function factorsRacePdo(): PDO
{
    $default = config('database.default');
    config(['database.connections.factors_race_a' => config("database.connections.{$default}")]);
    DB::purge('factors_race_a');
    $pdo = DB::connection('factors_race_a')->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

function factorsRaceAsyncOpen(): Connection
{
    /** @var array{host: string, port: int|string, database: string, username: string, password: string|null} $config */
    $config = config('database.connections.factors_race_a');
    $value = fn (mixed $part): string => "'".addcslashes((string) $part, "'\\")."'";
    $connection = pg_connect(sprintf('host=%s port=%s dbname=%s user=%s password=%s connect_timeout=5',
        $value($config['host']), $value($config['port']), $value($config['database']), $value($config['username']),
        $value($config['password'] ?? '')), PGSQL_CONNECT_FORCE_NEW);
    if ($connection === false) {
        throw new RuntimeException('factorsRaceAsyncOpen: no connection');
    }

    return $connection;
}

function factorsRaceAsyncCollect(Connection $connection): ?string
{
    $error = null;
    while (($result = pg_get_result($connection)) !== false) {
        if ($error === null && pg_result_status($result) === PGSQL_FATAL_ERROR) {
            $error = pg_result_error($result);
        }
    }

    return $error;
}

function factorsRaceAsyncRun(Connection $connection, string $sql): ?string
{
    pg_send_query($connection, $sql);

    return factorsRaceAsyncCollect($connection);
}

/** @return array{first: ?string, second: ?string, waited: bool} each side's error text (null = committed) */
function factorsRaceTwoWriters(PDO $first, string $firstSql, string $secondSql, string $isolation): array
{
    $second = factorsRaceAsyncOpen();
    $first->exec("SET lock_timeout = '5s'");
    try {
        factorsRaceAsyncRun($second, "SET lock_timeout = '5s'");
        factorsRaceAsyncRun($second, "BEGIN ISOLATION LEVEL {$isolation}");
        factorsRaceAsyncRun($second, 'SELECT 1'); // the second writer's snapshot is taken here, before the first writes

        $firstError = null;
        $first->beginTransaction();
        try {
            $first->exec("SET TRANSACTION ISOLATION LEVEL {$isolation}");
            $first->exec($firstSql);
        } catch (PDOException $e) {
            $firstError = $e->getMessage();
            $first->rollBack();
        }

        pg_send_query($second, $secondSql);
        usleep(150_000);
        $waited = pg_connection_busy($second);

        if ($firstError === null) {
            try {
                $first->commit();
            } catch (PDOException $e) {
                $firstError = $e->getMessage();
            }
        }

        $secondError = factorsRaceAsyncCollect($second);
        if ($secondError === null) {
            $secondError = factorsRaceAsyncRun($second, 'COMMIT');
        } else {
            factorsRaceAsyncRun($second, 'ROLLBACK');
        }

        return ['first' => $firstError, 'second' => $secondError, 'waited' => $waited];
    } finally {
        if ($first->inTransaction()) {
            $first->rollBack();
        }
        $first->exec("SET lock_timeout = '0'");
        pg_close($second);
    }
}

/**
 * Runs $work in $count forked children at once, each on its own connection at $isolation, and returns what each
 * one ended with: 'ok', the AuthProblem code, or 'error: <class>: <message>'.
 *
 * @param  Closure(int): mixed  $work  gets the child's number
 * @return list<string>
 */
function factorsRaceParallel(int $count, string $isolation, Closure $work): array
{
    $config = config('database.connections.'.config('database.default'));
    $config['isolation_level'] = strtolower($isolation);
    config(['database.connections.'.FACTORS_RACE_CHILD => $config]);

    $children = [];
    for ($i = 0; $i < $count; $i++) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('factorsRaceParallel: no socket pair');
        }
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('factorsRaceParallel: fork failed');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            factorsRaceChild($pair[1], $i, $work);
        }
        fclose($pair[1]);
        $children[$pid] = $pair[0];
    }

    // Barrier: every child has its connection open, then all start together.
    foreach ($children as $socket) {
        if (fread($socket, 5) !== 'ready') {
            throw new RuntimeException('factorsRaceParallel: a child did not get ready');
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
function factorsRaceChild(mixed $socket, int $number, Closure $work): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $result = 'error: no result';
    try {
        DB::setDefaultConnection(FACTORS_RACE_CHILD);
        DB::connection(FACTORS_RACE_CHILD)->statement("SET lock_timeout = '10s'");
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
function factorsRaceCommitted(Closure $make): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('factors_race_a');
    try {
        return DB::connection('factors_race_a')->transaction($make);
    } finally {
        DB::setDefaultConnection($default);
    }
}

function factorsRaceCleanupSince(PDO $pdo, string $marker): void
{
    $pdo->exec("SET lock_timeout = '0'");
    $pdo->exec('SET session_replication_role = replica');
    $tables = $pdo->query("SELECT c.relname FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.atttypid = 'uuid'::regtype
        WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        $statement = $pdo->prepare("DELETE FROM \"{$table}\" WHERE id >= ?::uuid");
        $statement->execute([$marker]);
    }
    $pdo->exec('SET session_replication_role = DEFAULT');
}

function factorsRaceValue(PDO $pdo, string $sql, array $params = []): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
}

/**
 * Commits the whole setting catalogue (the children read definitions on their own connections) when none is
 * committed yet, and removes it again after the test transaction has rolled back (the seeder's upsert in that
 * transaction holds the rows until then).
 */
function factorsRaceCommitCatalogue(PDO $pdo): bool
{
    if ((int) factorsRaceValue($pdo, 'SELECT count(*) FROM setting_definitions') > 0) {
        return false;
    }
    factorsRaceCommitted(fn () => (new SettingDefinitionSeeder)->run());

    return true;
}

/** Reads the settings the children use into the (array) cache, which the fork copies. */
function factorsRaceWarmSettings(User $user): void
{
    $settings = app(SettingsService::class);
    foreach (['pin.max_attempts', 'pin.lock_minutes', 'pin.daily_lock_attempts'] as $key) {
        $settings->int($key);
    }
    $settings->json('rate_limits.two_factor');
    try {
        app(Notifier::class)->notify($user, 'security.pin_locked');
    } catch (TemplateNotFound) {
    }
}

/** A committed user (fixture helpers on the race connection). */
function factorsRaceUser(array $roles, string $method = 'pin', bool $twoStepOn = true): User
{
    return factorsRaceCommitted(fn (): User => FactorsFixtures::user($roles, method: $method, twoStepOn: $twoStepOn));
}

/** Committed failure rows, whole seconds before now (SQL time compares, CLAUDE.md). */
function factorsRaceFailures(PDO $pdo, string $userId, string $event, string $factor, int $count): void
{
    for ($i = $count; $i >= 1; $i--) {
        $pdo->prepare('INSERT INTO auth_events (user_id, event, factor, occurred_at) VALUES (?, ?, ?, ?::timestamptz - make_interval(secs => ?))')
            ->execute([$userId, $event, $factor, CarbonImmutable::now()->format('Y-m-d H:i:s.uP'), $i * 10]);
    }
}

/** The child's own copy of the user, read on the child's connection (never the race connection's model). */
function factorsRaceFresh(string $userId): User
{
    return User::query()->findOrFail($userId);
}

beforeEach(function (): void {
    // The marker first, from the real clock, then the clock frozen at the next whole second: every id the frozen clock
    // makes (the audit rows) then sorts after the marker and the cleanup removes it. Frozen at the start of the current
    // second, with the marker taken after it, those ids sorted before the marker and stayed behind.
    $this->marker = (string) Str::uuid7();
    TestClock::install(CarbonImmutable::now('UTC')->addSecond()->startOfSecond()->format('Y-m-d H:i:s'));
    $this->pdo = factorsRacePdo();
    if (factorsRaceCommitCatalogue($this->pdo)) {
        // Registered after RefreshDatabase's rollback, so it runs once the test transaction has let go of the rows.
        $pdo = $this->pdo;
        $this->beforeApplicationDestroyed(fn () => $pdo->exec('DELETE FROM setting_definitions'));
    }
    FactorsFixtures::boot();
});

afterEach(function (): void {
    if ($this->pdo->inTransaction()) {
        $this->pdo->rollBack();
    }
    factorsRaceCleanupSince($this->pdo, $this->marker);
});

it('SignIn: 8 wrong PINs at once with 4 failures already: exactly one more is checked, then the lock answers (R26)', function (string $isolation): void {
    $user = factorsRaceUser(['PAT']);
    factorsRaceFailures($this->pdo, $user->id, 'pin_failed', 'pin', 4);
    factorsRaceWarmSettings($user);

    $results = factorsRaceParallel(8, $isolation, fn () => app(VerifyPin::class)->handle(factorsRaceFresh($user->id), '000999'));

    $counts = array_count_values(array_map(fn (string $r): string => str_contains($r, 'could not serialize') ? 'serialization' : $r, $results));
    expect($counts['pin_invalid'] ?? 0)->toBe(1, implode(' | ', $results))
        ->and(($counts['pin_locked'] ?? 0) + ($counts['serialization'] ?? 0))->toBe(7, implode(' | ', $results))
        ->and((int) factorsRaceValue($this->pdo, "SELECT count(*) FROM auth_events WHERE user_id = ? AND event = 'pin_failed'", [$user->id]))->toBe(5)
        ->and((int) factorsRaceValue($this->pdo, "SELECT count(*) FROM auth_events WHERE user_id = ? AND event = 'pin_locked'", [$user->id]))->toBe(1)
        ->and(factorsRaceValue($this->pdo, 'SELECT pin_locked_until IS NOT NULL FROM users WHERE id = ?', [$user->id]))->toBeTrue();
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('SignIn: one authenticator code sent twice at once passes once (replay guard on totp_last_step)', function (string $isolation): void {
    $user = factorsRaceUser(['OPS'], method: 'totp');
    factorsRaceWarmSettings($user);
    $code = FactorsFixtures::totpCode();

    $results = factorsRaceParallel(2, $isolation, fn () => app(VerifySecondStep::class)->handle(factorsRaceFresh($user->id), code: $code));

    expect($results)->toBe(['ok', 'totp_invalid'])
        ->and((int) factorsRaceValue($this->pdo, "SELECT count(*) FROM auth_events WHERE user_id = ? AND event = 'second_step_ok'", [$user->id]))->toBe(1);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('SignIn: one recovery code sent twice at once works once and is gone', function (string $isolation): void {
    $user = factorsRaceUser(['OPS'], method: 'totp');
    $codes = RecoveryCodes::generate($user->id);
    factorsRaceCommitted(fn () => UserTwoFactor::query()->where('user_id', $user->id)->sole()->forceFill(['recovery_codes_enc' => $codes['stored']])->save());
    factorsRaceWarmSettings($user);

    $results = factorsRaceParallel(2, $isolation, fn () => app(VerifySecondStep::class)->handle(factorsRaceFresh($user->id), recoveryCode: $codes['plain'][0]));

    $stored = factorsRaceCommitted(fn () => UserTwoFactor::query()->where('user_id', $user->id)->sole()->recovery_codes_enc);
    expect($results)->toBe(['ok', 'recovery_invalid'])
        ->and(RecoveryCodes::remaining($stored))->toBe(7);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('SignIn: two-step off racing a SUP grant never ends with SUP active and two-step off (raw SQL, R17)', function (string $isolation, string $order): void {
    $doctor = factorsRaceUser(['DOC']);
    $grant = "INSERT INTO user_roles (user_id, role_id) SELECT '{$doctor->id}', id FROM roles WHERE code = 'SUP';";
    $disable = "UPDATE user_two_factor SET enabled = false, disabled_at = now(), disabled_reason = 'user' WHERE user_id = '{$doctor->id}';";

    $outcome = $order === 'grant first'
        ? factorsRaceTwoWriters($this->pdo, $grant, $disable, $isolation)
        : factorsRaceTwoWriters($this->pdo, $disable, $grant, $isolation);

    $errors = array_values(array_filter([$outcome['first'], $outcome['second']]));
    expect($errors)->toHaveCount(1)
        ->and($outcome['waited'])->toBeTrue()
        ->and($errors[0])->toMatch('/two-step|could not serialize/');
    $supActive = (int) factorsRaceValue($this->pdo, "SELECT count(*) FROM user_roles ur JOIN roles r ON r.id = ur.role_id
        WHERE ur.user_id = ? AND r.code = 'SUP' AND ur.revoked_at IS NULL", [$doctor->id]) > 0;
    $twoStepOn = (bool) factorsRaceValue($this->pdo, 'SELECT enabled FROM user_two_factor WHERE user_id = ?', [$doctor->id]);
    expect($supActive && ! $twoStepOn)->toBeFalse();
})->with(['READ COMMITTED', 'REPEATABLE READ'])->with(['grant first', 'disable first']);

it('SignIn: two GrantRole calls on one user at once wait for each other, no deadlock, both roles in force', function (string $isolation): void {
    $doctor = factorsRaceUser(['DOC']);
    $roles = ['SUP', 'DUT'];

    $results = factorsRaceParallel(2, $isolation, fn (int $i) => app(GrantRole::class)->handle(factorsRaceFresh($doctor->id), $roles[$i]));

    expect($results)->toBe(['ok', 'ok'])
        ->and((int) factorsRaceValue($this->pdo, "SELECT count(*) FROM user_roles ur JOIN roles r ON r.id = ur.role_id
            WHERE ur.user_id = ? AND r.code IN ('SUP', 'DUT') AND ur.revoked_at IS NULL", [$doctor->id]))->toBe(2)
        ->and(factorsRaceValue($this->pdo, 'SELECT two_factor_required FROM users WHERE id = ?', [$doctor->id]))->toBeTrue();
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('SignIn: GrantRole of SUP to a doctor with two-step off, racing a raw two-step off, ends with two-step on', function (string $isolation): void {
    $doctor = factorsRaceUser(['DOC'], twoStepOn: false);
    factorsRaceWarmSettings($doctor);

    $results = factorsRaceParallel(2, $isolation, function (int $i) use ($doctor): void {
        if ($i === 0) {
            app(GrantRole::class)->handle(factorsRaceFresh($doctor->id), 'SUP');
        } else {
            DB::transaction(fn () => DB::update("UPDATE user_two_factor SET enabled = false, disabled_at = now(), disabled_reason = 'user' WHERE user_id = ?", [$doctor->id]));
        }
    });

    $supActive = (int) factorsRaceValue($this->pdo, "SELECT count(*) FROM user_roles ur JOIN roles r ON r.id = ur.role_id
        WHERE ur.user_id = ? AND r.code = 'SUP' AND ur.revoked_at IS NULL", [$doctor->id]) > 0;
    $twoStepOn = (bool) factorsRaceValue($this->pdo, 'SELECT enabled FROM user_two_factor WHERE user_id = ?', [$doctor->id]);
    expect($supActive && ! $twoStepOn)->toBeFalse(implode(' | ', $results))
        ->and($results)->toContain('ok');
})->with(['READ COMMITTED', 'REPEATABLE READ']);
