<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Crypto\BlindIndex;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\SettingChangedMeanwhile;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Admin\Actions\AreaInUse;
use App\Modules\Admin\Actions\CmsRefused;
use App\Modules\Admin\Actions\DeleteArea;
use App\Modules\Admin\Actions\DeleteCmsImage;
use App\Modules\Admin\Actions\PublishCmsVersion;
use App\Modules\Admin\Actions\SaveCmsDraft;
use App\Modules\Admin\Actions\SetCmsEntryOrder;
use App\Modules\Admin\Actions\SetCoverage;
use App\Modules\Admin\Actions\UpdateArea;
use App\Modules\Admin\Models\Area;
use App\Modules\Admin\Models\CmsEntry;
use App\Modules\Admin\Models\CmsEntryVersion;
use App\Modules\Foundation\Actions\ChangeStaffPhone;
use App\Modules\Foundation\Actions\DeleteCustomRole;
use App\Modules\Foundation\Actions\RevokeRole;
use App\Modules\Foundation\Actions\SetStaffRoles;
use App\Modules\Foundation\Actions\UpdateRolePermissions;
use App\Modules\Foundation\Actions\UpdateStaffProfile;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Models\StaffApproval;
use App\Modules\Foundation\Support\SecondAdminApproval;
use App\Modules\Services\Models\Partner;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PgSql\Connection as PgConnection;
use Tests\Support\AccessFixtures;
use Tests\Support\CmsFixtures;
use Tests\Support\CommittedChild;
use Tests\Support\ContentFixtures;
use Tests\Support\RaceTurn;
use Tests\Support\SettingsFixtures;

/*
 * The WP-09 races, one file (plan-WP-09 step 4): Settings, Access, Rules, Content and Cms, each in its own describe
 * block with its own hooks, as they were written in five files by the build groups. Pest helpers are global, so
 * every helper and constant keeps its group prefix (wp09Settings..., wp09Access..., wp09Rules..., wp09Content...,
 * wp09CmsRace...). Runs on the race database with committed caches (tests/Feature/Schema/Concurrency).
 */

/*
 * The settings races of plan-WP-09 (decisions 4, 5b and 6), with real connections and real commits, at READ
 * COMMITTED and REPEATABLE READ. The house pattern of StaleWriteRaceTest: forked children (pcntl), each on its OWN
 * connection, a barrier, SIGKILL at the end so no destructor closes the parent's session. Committed fixtures are made
 * in a CommittedChild and removed by CommittedChild::cleanUp() (every row from the marker on, and the definition).
 *
 * - Two saves from the same page (same expected version): exactly one passes, the other is the stale_write, on a
 *   level that holds a row and on one that holds none yet.
 * - An area or a custom role deleted while an override naming it is saved: whichever commits first wins, the other is
 *   refused (the no-op UPDATE lock of settings_scope_target_guard and the delete guard), in both orders.
 * - A REPEATABLE READ reader whose snapshot is older than a committed write never stores the old value under the new
 *   cache token (decision 5b).
 *
 * Every helper here is prefixed wp09Settings (one global namespace for all Pest files).
 */

const WP09_SETTINGS_RACE_KEY = 'test.wp09_race';
const WP09_SETTINGS_RACE_CHILD = 'wp09_settings_race_child';

/** Another connection of the test database, at $isolation when given. */
function wp09SettingsConnection(string $name, ?string $isolation = null): void
{
    $config = config('database.connections.'.config('database.default'));
    if ($isolation !== null) {
        $config['isolation_level'] = strtolower($isolation);
    }
    config(["database.connections.{$name}" => $config]);
    DB::purge($name);
}

/**
 * Runs $work in two forked children at once, each on its own connection at $isolation, and gives what each ended
 * with, sorted: "<label> ok", "<label> stale_write", "<label> refused" or "<label> error: ...".
 *
 * @param  array<string, Closure(): mixed>  $work  label => what that child does
 * @return list<string>
 */
function wp09SettingsParallel(string $isolation, array $work): array
{
    wp09SettingsConnection(WP09_SETTINGS_RACE_CHILD, $isolation);

    $children = [];
    foreach ($work as $label => $run) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('wp09SettingsParallel: no socket pair');
        }
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('wp09SettingsParallel: fork failed');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            wp09SettingsChild($pair[1], (string) $label, $run);
        }
        fclose($pair[1]);
        $children[$pid] = $pair[0];
    }

    foreach ($children as $socket) {
        if (fread($socket, 5) !== 'ready') {
            throw new RuntimeException('wp09SettingsParallel: a child did not get ready');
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
function wp09SettingsChild(mixed $socket, string $label, Closure $run): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $result = "{$label} error: no result";
    try {
        DB::setDefaultConnection(WP09_SETTINGS_RACE_CHILD);
        DB::connection(WP09_SETTINGS_RACE_CHILD)->statement("SET lock_timeout = '10s'");
        fwrite($socket, 'ready');
        fread($socket, 1);
        try {
            $run();
            $result = "{$label} ok";
        } catch (SettingChangedMeanwhile) {
            $result = "{$label} stale_write";
        } catch (InvalidSettingValue) {
            $result = "{$label} refused";
        } catch (QueryException $e) {
            // The guards answer with their own SQLSTATE: 23503 (the target is gone), 23001 (the target is in use).
            $result = in_array($e->getCode(), ['23503', '23001'], true) ? "{$label} refused" : "{$label} error: ".$e->getMessage();
        } catch (Throwable $e) {
            $result = "{$label} error: ".$e::class.': '.str_replace("\n", ' ', $e->getMessage());
        }
    } catch (Throwable $e) {
        $result = "{$label} error: setup: ".$e->getMessage();
    } finally {
        fwrite($socket, $result);
        fflush($socket);
        posix_kill(posix_getpid(), SIGKILL);
    }
    exit(1); // not reached
}

/**
 * Commits the race definition, one global value (version 1) and the targets, and gives the target ids.
 *
 * @return array{area: string, role: string}
 */
function wp09SettingsFixtures(string $cacheDir): array
{
    /** @var array{area: string, role: string} $ids */
    $ids = CommittedChild::run($cacheDir, function (): array {
        SettingsFixtures::definition(WP09_SETTINGS_RACE_KEY);
        app()->build(SettingsService::class)->asSystem()->set(WP09_SETTINGS_RACE_KEY, 20, SettingScope::global(), 'Race fixture');

        return [
            'area' => (string) Area::factory()->create()->getKey(),
            'role' => (string) Role::factory()->create()->getKey(),
        ];
    });

    // One save rolled back in this process loads every class of the save path before the children fork: a cold
    // child autoloading from the bind mount took about 200 ms to reach its insert, longer than the 150 ms head start.
    try {
        DB::transaction(function (): never {
            wp09SettingsSave(SettingScope::global(), 21);

            throw new RuntimeException('wp09SettingsFixtures warm-up');
        });
    } catch (RuntimeException $e) {
        if ($e->getMessage() !== 'wp09SettingsFixtures warm-up') {
            throw $e;
        }
    }

    return $ids;
}

function wp09SettingsSave(SettingScope $scope, int $value, ?int $expectedVersion = null): void
{
    app()->build(SettingsService::class)->asSystem()
        ->set(WP09_SETTINGS_RACE_KEY, $value, $scope, 'Race save', expectedVersion: $expectedVersion);
}

/*
 * The access races of plan-WP-09 (Proof, decisions 33, 35, 37, 54, 6), at READ COMMITTED and REPEATABLE READ, with real
 * commits: the real Actions in forked children, each on its own connection, released together at a barrier (the
 * RevokeRaceTest pattern; every helper here is prefixed wp09Access, Pest helpers being global functions). Who may act
 * is not under test here: the children run with every catalogue key and a fresh step-up (fakes bound before the fork),
 * so only the database decides. Fixtures are committed through wp09_access_a; every row made is removed at the end by
 * its UUIDv7 key (triggers off for that cleanup session only), the catalogue rows of the run included.
 */

const WP09_ACCESS_CHILD = 'wp09_access_child';

function wp09AccessPdo(): PDO
{
    $default = config('database.default');
    config(['database.connections.wp09_access_a' => config("database.connections.{$default}")]);
    DB::purge('wp09_access_a');
    $pdo = DB::connection('wp09_access_a')->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

/**
 * Runs $work in $count forked children at once, each on its own connection at $isolation: 'ok', the refusal code
 * (any exception with a `problem` code, or stale_write), or 'error: ...' per child, sorted.
 *
 * @param  Closure(int): mixed  $work
 * @return list<string>
 */
function wp09AccessParallel(int $count, string $isolation, Closure $work): array
{
    $config = config('database.connections.'.config('database.default'));
    $config['isolation_level'] = strtolower($isolation);
    config(['database.connections.'.WP09_ACCESS_CHILD => $config]);

    $children = [];
    for ($i = 0; $i < $count; $i++) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('wp09AccessParallel: no socket pair');
        }
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('wp09AccessParallel: fork failed');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            wp09AccessChild($pair[1], $i, $work);
        }
        fclose($pair[1]);
        $children[$pid] = $pair[0];
    }
    foreach ($children as $socket) {
        if (fread($socket, 5) !== 'ready') {
            throw new RuntimeException('wp09AccessParallel: a child did not get ready');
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
function wp09AccessChild(mixed $socket, int $number, Closure $work): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $result = 'error: no result';
    try {
        DB::setDefaultConnection(WP09_ACCESS_CHILD);
        DB::connection(WP09_ACCESS_CHILD)->statement("SET lock_timeout = '10s'");
        fwrite($socket, 'ready');
        fread($socket, 1);
        try {
            $work($number);
            $result = 'ok';
        } catch (Throwable $e) {
            $result = match (true) {
                property_exists($e, 'problem') && is_string($e->problem) => $e->problem,
                $e instanceof StaleWrite => 'stale_write',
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
function wp09AccessCommitted(Closure $make): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('wp09_access_a');
    try {
        return DB::connection('wp09_access_a')->transaction($make);
    } finally {
        DB::setDefaultConnection($default);
    }
}

function wp09AccessCleanupSince(PDO $pdo, string $marker): void
{
    $pdo->exec("SET lock_timeout = '0'");
    $pdo->exec('SET session_replication_role = replica');
    // Grants of the roles and permissions made in this test (role_permissions has no id of its own).
    $pdo->prepare('DELETE FROM role_permissions WHERE role_id >= ?::uuid OR permission_id >= ?::uuid')->execute([$marker, $marker]);
    $tables = $pdo->query("SELECT c.relname FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.atttypid = 'uuid'::regtype
        WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        $pdo->prepare("DELETE FROM \"{$table}\" WHERE id >= ?::uuid")->execute([$marker]);
    }
    $pdo->prepare('DELETE FROM staff_profiles WHERE user_id >= ?::uuid')->execute([$marker]);
    $pdo->exec('DELETE FROM personal_access_tokens p WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.id = p.tokenable_id)');
    $pdo->exec('SET session_replication_role = DEFAULT');
}

function wp09AccessValue(PDO $pdo, string $sql, array $params = []): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
}

/** Active users holding an active ADM grant whose second step is enrolled, among $ids. */
function wp09AccessEnrolledAdmins(PDO $pdo, array $ids): int
{
    $in = implode(',', array_fill(0, count($ids), '?'));

    return (int) wp09AccessValue($pdo, "SELECT count(DISTINCT u.id) FROM users u
        JOIN user_roles ur ON ur.user_id = u.id AND ur.revoked_at IS NULL
        JOIN roles r ON r.id = ur.role_id AND r.code = 'ADM'
        JOIN user_two_factor f ON f.user_id = u.id AND f.enabled AND f.enrol_until IS NULL
        WHERE u.status = 'active' AND u.pin_hash IS NOT NULL AND u.id IN ({$in})", $ids);
}

/** @param  list<string>  $roles */
function wp09AccessStaff(array $roles, string $name): User
{
    return wp09AccessCommitted(fn (): User => AccessFixtures::staff($roles, $name));
}

function wp09AccessUser(string $id): User
{
    return User::query()->findOrFail($id);
}

/*
 * The rule data races of plan-WP-09 (decision 16b), with two real connections and real commits, at READ COMMITTED
 * and REPEATABLE READ. critical_alerts_rule_active_guard makes a no-op UPDATE of the rule set row (limited to an
 * ACTIVE row) before an alert goes in, so an alert and the publish that retires its set serialise:
 *
 * - alert first, publish second: the publish waits for the alert; at READ COMMITTED both commit (the alert was raised
 *   while its set was live), at REPEATABLE READ the publish gets 40001 (the publisher retries).
 * - publish first, alert second: the alert waits for the publish; at READ COMMITTED it then finds its set retired and
 *   is refused by the guard, at REPEATABLE READ it gets 40001. Never an alert on a retired list.
 * - two alerts at once on the same set: the second waits; at READ COMMITTED both commit, at REPEATABLE READ the
 *   second gets 40001. That is the fact WP-18's alert writer rests on: it retries on 40001.
 *
 * The schedule is fixed, not left to chance: the second writer opens its transaction and takes its snapshot first,
 * then the first writer writes (and holds its lock), then the second writer sends its statement and is seen waiting,
 * then the first commits. Fixtures are committed through a setup connection and removed at the end (triggers off for
 * that cleanup session only). Every helper here is prefixed wp09Rules (one global namespace for all Pest files).
 */

/** A PDO connection of its own to the test database (committing outside the test's transaction). */
function wp09RulesConnection(string $name): PDO
{
    config(["database.connections.{$name}" => config('database.connections.'.config('database.default'))]);
    DB::purge($name);
    $pdo = DB::connection($name)->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

/** @param  list<mixed>  $params */
function wp09RulesValue(PDO $pdo, string $sql, array $params = []): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->columnCount() > 0 ? $statement->fetchColumn() : null;
}

/** Removes what an interrupted earlier run of this file left committed (its users carry a wp09-rules address). */
function wp09RulesSweep(PDO $pdo): void
{
    foreach ($pdo->query("SELECT id FROM users WHERE email LIKE 'wp09-rules-%@example.test'")->fetchAll(PDO::FETCH_COLUMN) as $user) {
        wp09RulesCleanup($pdo, (string) $user);
    }
}

/** A libpq connection of its own (the second writer: its statement is sent and seen waiting). */
function wp09RulesAsyncOpen(string $name): PgConnection
{
    /** @var array{host: string, port: int|string, database: string, username: string, password: string|null} $config */
    $config = config("database.connections.{$name}");
    $quote = fn (mixed $part): string => "'".addcslashes((string) $part, "'\\")."'";
    $connection = pg_connect(sprintf('host=%s port=%s dbname=%s user=%s password=%s connect_timeout=5',
        $quote($config['host']), $quote($config['port']), $quote($config['database']), $quote($config['username']),
        $quote($config['password'] ?? '')), PGSQL_CONNECT_FORCE_NEW);
    if ($connection === false) {
        throw new RuntimeException('wp09RulesAsyncOpen: no connection');
    }

    return $connection;
}

/** Waits for every result of what was sent on $connection; gives the first error text, or null. */
function wp09RulesAsyncCollect(PgConnection $connection): ?string
{
    $error = null;
    while (($result = pg_get_result($connection)) !== false) {
        if ($error === null && pg_result_status($result) === PGSQL_FATAL_ERROR) {
            $error = pg_result_error($result);
        }
    }

    return $error;
}

function wp09RulesAsyncRun(PgConnection $connection, string $sql): ?string
{
    pg_send_query($connection, $sql);

    return wp09RulesAsyncCollect($connection);
}

/**
 * The fixed schedule (see above). Each side's error text (null = committed), and whether the second writer was still
 * waiting when the first one committed.
 *
 * @return array{first: ?string, second: ?string, waited: bool}
 */
function wp09RulesTwoWriters(PDO $first, string $firstSql, string $secondSql, string $isolation): array
{
    $second = wp09RulesAsyncOpen('wp09_rules_a');
    $first->exec("SET lock_timeout = '5s'");
    try {
        wp09RulesAsyncRun($second, "SET lock_timeout = '5s'");
        wp09RulesAsyncRun($second, "BEGIN ISOLATION LEVEL {$isolation}");
        wp09RulesAsyncRun($second, 'SELECT 1'); // the second writer's snapshot is taken here, before the first writes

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
        usleep(200_000); // ample: the second writer reaches the row lock within milliseconds
        $waited = pg_connection_busy($second);

        if ($firstError === null) {
            try {
                $first->commit();
            } catch (PDOException $e) {
                $firstError = $e->getMessage();
            }
        }

        $secondError = wp09RulesAsyncCollect($second);
        if ($secondError === null) {
            $secondError = wp09RulesAsyncRun($second, 'COMMIT');
        } else {
            wp09RulesAsyncRun($second, 'ROLLBACK');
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
 * Committed rows: a patient with two observations, an ACTIVE critical values set (sample mode) with one rule, and an
 * in-review set of the same kind with one rule, ready to be published.
 *
 * @return array{user: string, person: string, observations: list<string>, active: string, rule: string, next: string}
 */
function wp09RulesSeed(PDO $pdo): array
{
    $tag = Str::lower(Str::random(10));
    $user = (string) wp09RulesValue($pdo, "INSERT INTO users (account_kind, email) VALUES ('patient', ?) RETURNING id", ["wp09-rules-{$tag}@example.test"]);
    $person = (string) wp09RulesValue($pdo, "INSERT INTO persons (user_id, display_name, birth_date, sex, preferred_language, completeness_pct, created_by, is_sample)
        VALUES (?, 'Race Patient', '1990-01-01', 'male', 'bn', 50, ?, true) RETURNING id", [$user, $user]);
    $observations = [];
    foreach ([1, 2] as $n) {
        $observations[] = (string) wp09RulesValue($pdo, "INSERT INTO observations (person_id, code, label, value_num, unit, source, observed_at, entered_by, danger_check)
            VALUES (?, 'potassium', 'Potassium', 7.1, 'mmol/L', 'doctor', now(), ?, 'checked') RETURNING id", [$person, $user]);
    }

    $version = (int) wp09RulesValue($pdo, "SELECT coalesce(max(version_no), 0) FROM rule_sets WHERE kind = 'critical_values'");
    $set = function (int $versionNo) use ($pdo, $user): array {
        $id = (string) wp09RulesValue($pdo, "INSERT INTO rule_sets (kind, version_no, status, title, change_note, created_by, sample_mode)
            VALUES ('critical_values', ?, 'draft', 'Race list', 'Race test', ?, true) RETURNING id", [$versionNo, $user]);
        $rule = (string) wp09RulesValue($pdo, "INSERT INTO critical_value_rules (rule_set_id, code, unit, low_critical, high_critical, message_bn, message_en)
            VALUES (?, 'potassium', 'mmol/L', 2.8, 6.0, 'পটাশিয়াম বিপজ্জনক মাত্রায়।', 'Potassium is at a dangerous level.') RETURNING id", [$id]);

        return [$id, $rule];
    };
    [$active, $rule] = $set($version + 1);
    wp09RulesValue($pdo, "UPDATE rule_sets SET status = 'active', reviewed_by = created_by, published_by = created_by, published_at = now() WHERE id = ?", [$active]);
    [$next] = $set($version + 2);
    wp09RulesValue($pdo, "UPDATE rule_sets SET status = 'in_review' WHERE id = ?", [$next]);

    return ['user' => $user, 'person' => $person, 'observations' => $observations, 'active' => $active, 'rule' => $rule, 'next' => $next];
}

/** Removes every committed row of one seed, by its user (triggers off for this cleanup session only). */
function wp09RulesCleanup(PDO $pdo, string $user): void
{
    $pdo->exec('SET session_replication_role = replica');
    try {
        $observations = 'SELECT o.id FROM observations o JOIN persons p ON p.id = o.person_id WHERE p.user_id = ?';
        $sets = 'SELECT id FROM rule_sets WHERE created_by = ?';
        wp09RulesValue($pdo, "DELETE FROM critical_alerts WHERE observation_id IN ({$observations})", [$user]);
        wp09RulesValue($pdo, "DELETE FROM observations WHERE id IN ({$observations})", [$user]);
        wp09RulesValue($pdo, "DELETE FROM critical_value_rules WHERE rule_set_id IN ({$sets})", [$user]);
        wp09RulesValue($pdo, 'DELETE FROM rule_sets WHERE created_by = ?', [$user]);
        wp09RulesValue($pdo, 'DELETE FROM persons WHERE user_id = ?', [$user]);
        wp09RulesValue($pdo, 'DELETE FROM audit_logs WHERE actor_user_id = ?', [$user]);
        wp09RulesValue($pdo, 'DELETE FROM users WHERE id = ?', [$user]);
    } finally {
        $pdo->exec('SET session_replication_role = DEFAULT');
    }
}

/** The SQL of one alert on the active set's rule, for the observation $n (0 or 1). */
function wp09RulesAlertSql(array $ids, int $n): string
{
    return sprintf("INSERT INTO critical_alerts (observation_id, rule_id, raised_at) VALUES ('%s', '%s', now())", $ids['observations'][$n], $ids['rule']);
}

/** The SQL of the publish that retires the active set: the old one retired, the next one made active. */
function wp09RulesPublishSql(array $ids): string
{
    return sprintf(
        "UPDATE rule_sets SET status = 'retired' WHERE id = '%s'; UPDATE rule_sets SET status = 'active', reviewed_by = created_by, published_by = created_by, published_at = now() WHERE id = '%s'",
        $ids['active'],
        $ids['next'],
    );
}

/*
 * The area races of plan-WP-09 (decisions 6, 22, 23 and 53), real connections and real commits, at READ COMMITTED
 * and REPEATABLE READ; the house pattern of Wp09RaceTest (Settings) (forked children on their own connections, a
 * barrier, SIGKILL at the end). Committed fixtures are made in a CommittedChild and removed by cleanUp().
 *
 * - Two coverage saves, or two renames, of one area from the same page: exactly one passes, the other is stale_write.
 * - A coverage save against a partner write naming that upazila (partners_guard locks the upazila with a no-op
 *   UPDATE): the save waits or fails to serialise, retries once and passes; both commit.
 * - DeleteArea against an override of that area: whichever commits first wins, the other is refused (area_in_use, or
 *   the scope-target guard), in both orders.
 *
 * Every helper here is prefixed wp09Content (one global namespace for all Pest files).
 */

const WP09_CONTENT_RACE_KEY = 'test.wp09_content_race';
const WP09_CONTENT_RACE_CHILD = 'wp09_content_race_child';

function wp09ContentConnection(string $name, ?string $isolation = null): void
{
    $config = config('database.connections.'.config('database.default'));
    if ($isolation !== null) {
        $config['isolation_level'] = strtolower($isolation);
    }
    config(["database.connections.{$name}" => $config]);
    DB::purge($name);
}

/**
 * Runs $work in forked children at once, each on its own connection at $isolation, signed in as $userId, and gives
 * what each ended with, sorted: "<label> ok", "<label> stale_write", "<label> refused" or "<label> error: ...".
 *
 * @param  array<string, Closure(): mixed>  $work
 * @return list<string>
 */
function wp09ContentParallel(string $isolation, string $userId, array $work): array
{
    wp09ContentConnection(WP09_CONTENT_RACE_CHILD, $isolation);

    $children = [];
    foreach ($work as $label => $run) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('wp09ContentParallel: no socket pair');
        }
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('wp09ContentParallel: fork failed');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            wp09ContentChild($pair[1], (string) $label, $userId, $run);
        }
        fclose($pair[1]);
        $children[$pid] = $pair[0];
    }

    foreach ($children as $socket) {
        if (fread($socket, 5) !== 'ready') {
            throw new RuntimeException('wp09ContentParallel: a child did not get ready');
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
function wp09ContentChild(mixed $socket, string $label, string $userId, Closure $run): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $result = "{$label} error: no result";
    try {
        DB::setDefaultConnection(WP09_CONTENT_RACE_CHILD);
        DB::connection(WP09_CONTENT_RACE_CHILD)->statement("SET lock_timeout = '10s'");
        Auth::setUser(User::query()->findOrFail($userId));
        fwrite($socket, 'ready');
        fread($socket, 1);
        try {
            $run();
            $result = "{$label} ok";
        } catch (StaleWrite) {
            $result = "{$label} stale_write";
        } catch (AreaInUse|InvalidSettingValue) {
            $result = "{$label} refused";
        } catch (QueryException $e) {
            $result = in_array($e->getCode(), ['23503', '23001'], true) ? "{$label} refused" : "{$label} error: ".$e->getMessage();
        } catch (Throwable $e) {
            $result = "{$label} error: ".$e::class.': '.str_replace("\n", ' ', $e->getMessage());
        }
    } catch (Throwable $e) {
        $result = "{$label} error: setup: ".$e->getMessage();
    } finally {
        fwrite($socket, $result);
        fflush($socket);
        posix_kill(posix_getpid(), SIGKILL);
    }
    exit(1); // not reached
}

/**
 * Commits a district with one covered upazila, a staff user and the race definition; warms the save paths.
 *
 * @return array{district: string, upazila: string, user: string}
 */
function wp09ContentFixtures(string $cacheDir): array
{
    /** @var array{district: string, upazila: string, user: string} $ids */
    $ids = CommittedChild::run($cacheDir, function (): array {
        SettingsFixtures::definition(WP09_CONTENT_RACE_KEY);
        $district = Area::factory()->level('district')->create(['in_coverage' => true]);
        $upazila = Area::factory()->level('upazila')->create(['parent_id' => $district->id, 'in_coverage' => true]);

        return [
            'district' => (string) $district->id,
            'upazila' => (string) $upazila->id,
            'user' => (string) User::factory()->kind('staff')->create()->getKey(),
        ];
    });

    // One rolled-back pass of each path loads its classes before the children fork (a cold child is slow to start).
    Auth::setUser(User::query()->findOrFail($ids['user']));
    try {
        DB::transaction(function () use ($ids): never {
            app(UpdateArea::class)->handle($ids['upazila'], ['name_bn' => 'ক', 'name_en' => 'Warm', 'sort' => 1], (string) ETag::of('areas', $ids['upazila']), 'Warm-up');
            app(SetCoverage::class)->handle([['area_id' => $ids['upazila'], 'in_coverage' => false, 'version' => (string) ETag::of('areas', $ids['upazila'])]], 'Warm-up');
            app(SettingsService::class)->asSystem()->set(WP09_CONTENT_RACE_KEY, 3, SettingScope::area($ids['upazila']), 'Warm-up');

            throw new RuntimeException('wp09ContentFixtures warm-up');
        });
    } catch (RuntimeException $e) {
        if ($e->getMessage() !== 'wp09ContentFixtures warm-up') {
            throw $e;
        }
    }
    Auth::forgetUser();

    return $ids;
}

function wp09ContentCheck(): Connection
{
    wp09ContentConnection('wp09_content_check');

    return DB::connection('wp09_content_check');
}

/*
 * The CMS races of plan-WP-09 (decisions 40, 42a and 44), real connections and real commits, at READ COMMITTED and
 * REPEATABLE READ; the house pattern of Wp09RaceTest (Content) (forked children on their own connections, a barrier,
 * SIGKILL at the end). Committed fixtures are made in a CommittedChild and removed by cleanUp().
 *
 * - Two saves of the same next version of one entry: the UNIQUE (entry_id, version) lets exactly one through, the other
 *   is stale_write (the database holds the rule, decision 40).
 * - A publish of a version that names a picture against the delete of that picture, in both orders: exactly one passes,
 *   the other is refused (image_in_use or image_deleted); a published version never names a deleted picture.
 * - Two order saves of one slug, one from the bn row and one from the en row: the language rows are locked in id order
 *   first, so they wait for each other (no deadlock); exactly one passes, the other is stale_write.
 *
 * Every helper here is prefixed wp09CmsRace (one global namespace for all Pest files).
 */

const WP09_CMS_RACE_CHILD = 'wp09_cms_race_child';

function wp09CmsRaceConnection(string $name, ?string $isolation = null): void
{
    $config = config('database.connections.'.config('database.default'));
    if ($isolation !== null) {
        $config['isolation_level'] = strtolower($isolation);
    }
    config(["database.connections.{$name}" => $config]);
    DB::purge($name);
}

/**
 * Runs $work in forked children at once, each on its own connection at $isolation, signed in as $userId, and gives
 * what each ended with, sorted: "<label> ok", "<label> stale_write", "<label> refused" or "<label> error: ...".
 *
 * @param  array<string, Closure(): mixed>  $work
 * @return list<string>
 */
function wp09CmsRaceParallel(string $isolation, string $userId, array $work): array
{
    wp09CmsRaceConnection(WP09_CMS_RACE_CHILD, $isolation);

    $children = [];
    foreach ($work as $label => $run) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('wp09CmsRaceParallel: no socket pair');
        }
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('wp09CmsRaceParallel: fork failed');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            wp09CmsRaceChild($pair[1], (string) $label, $userId, $run);
        }
        fclose($pair[1]);
        $children[$pid] = $pair[0];
    }

    foreach ($children as $socket) {
        if (fread($socket, 5) !== 'ready') {
            throw new RuntimeException('wp09CmsRaceParallel: a child did not get ready');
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
function wp09CmsRaceChild(mixed $socket, string $label, string $userId, Closure $run): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $result = "{$label} error: no result";
    try {
        DB::setDefaultConnection(WP09_CMS_RACE_CHILD);
        DB::connection(WP09_CMS_RACE_CHILD)->statement("SET lock_timeout = '10s'");
        Auth::setUser(User::query()->findOrFail($userId));
        fwrite($socket, 'ready');
        fread($socket, 1);
        try {
            $run();
            $result = "{$label} ok";
        } catch (StaleWrite) {
            $result = "{$label} stale_write";
        } catch (CmsRefused|ValidationException) {
            $result = "{$label} refused";
        } catch (QueryException $e) {
            $result = "{$label} error: ".$e->getCode().' '.str_replace("\n", ' ', $e->getMessage());
        } catch (Throwable $e) {
            $result = "{$label} error: ".$e::class.': '.str_replace("\n", ' ', $e->getMessage());
        }
    } catch (Throwable $e) {
        $result = "{$label} error: setup: ".$e->getMessage();
    } finally {
        fwrite($socket, $result);
        fflush($socket);
        posix_kill(posix_getpid(), SIGKILL);
    }
    exit(1); // not reached
}

/**
 * Commits a staff user, the bn and en entries of one service slug (version 1 each), a picture row under cms/images/{id}
 * and, on the en entry, a version 2 that names the picture; warms the paths.
 *
 * @return array{user: string, bn: string, en: string, file: string, imageVersion: string}
 */
function wp09CmsRaceFixtures(string $cacheDir): array
{
    /** @var array{user: string, bn: string, en: string, file: string, imageVersion: string} $ids */
    $ids = CommittedChild::run($cacheDir, function (): array {
        $user = User::factory()->kind('staff')->create();
        $bn = CmsEntry::factory()->create(['kind' => 'service', 'slug' => 'race-'.bin2hex(random_bytes(4)), 'locale' => 'bn']);
        $en = CmsEntry::factory()->create(['kind' => 'service', 'slug' => $bn->slug, 'locale' => 'en']);
        foreach ([$bn, $en] as $entry) {
            CmsEntryVersion::factory()->create(['entry_id' => $entry->id, 'version' => 1, 'blocks' => [CmsFixtures::paragraph()], 'edited_by' => $user->id]);
        }
        $file = ContentFixtures::fileRow('cms/images/{id}');
        $imageVersion = CmsEntryVersion::factory()->create([
            'entry_id' => $en->id, 'version' => 2, 'blocks' => [CmsFixtures::imageBlock($file)], 'edited_by' => $user->id,
        ]);

        return ['user' => (string) $user->id, 'bn' => (string) $bn->id, 'en' => (string) $en->id, 'file' => $file, 'imageVersion' => (string) $imageVersion->id];
    });

    // One rolled-back pass of each path loads its classes before the children fork (a cold child is slow to start).
    Auth::setUser(User::query()->findOrFail($ids['user']));
    try {
        DB::transaction(function () use ($ids): never {
            app(SaveCmsDraft::class)->handle($ids['bn'], 1, wp09CmsRaceDraft('Warm'), $ids['user']);
            app(SetCmsEntryOrder::class)->handle($ids['bn'], 1, (string) ETag::of('cms_entries', $ids['bn']));

            throw new RuntimeException('wp09CmsRaceFixtures warm-up');
        });
    } catch (RuntimeException $e) {
        if ($e->getMessage() !== 'wp09CmsRaceFixtures warm-up') {
            throw $e;
        }
    }
    Auth::forgetUser();

    return $ids;
}

/** @return array{title: string, summary: null, blocks: list<array<string, mixed>>, seo: array{title: null, description: null}} */
function wp09CmsRaceDraft(string $title): array
{
    return ['title' => $title, 'summary' => null, 'blocks' => [CmsFixtures::paragraph($title)], 'seo' => ['title' => null, 'description' => null]];
}

function wp09CmsRaceCheck(): Connection
{
    wp09CmsRaceConnection('wp09_cms_race_check');

    return DB::connection('wp09_cms_race_check');
}

describe('Settings', function (): void {
    it('lets exactly one of two saves from the same page through, on a level with a row and on one without', function (string $isolation, string $level): void {
        $marker = CommittedChild::marker();
        $cacheDir = storage_path('framework/cache/test-wp09-settings-race-'.bin2hex(random_bytes(4)));

        try {
            $ids = wp09SettingsFixtures($cacheDir);
            // Global holds version 1; the area level holds nothing yet (version 0).
            [$scope, $page] = $level === 'global' ? [SettingScope::global(), 1] : [SettingScope::area($ids['area']), 0];

            $results = wp09SettingsParallel($isolation, [
                'first' => fn () => wp09SettingsSave($scope, 31, $page),
                'second' => fn () => wp09SettingsSave($scope, 32, $page),
            ]);

            [$scopeType, $scopeId] = $scope->target();
            wp09SettingsConnection('wp09_settings_check');
            $versions = DB::connection('wp09_settings_check')->table('setting_changes')->where('key', WP09_SETTINGS_RACE_KEY)
                ->where('scope_type', $scopeType->value)->where('scope_id', $scopeId)->pluck('version')->all();
            DB::purge('wp09_settings_check');

            // Either child may win: compare the outcomes without their labels.
            $outcomes = array_map(fn (string $r): string => explode(' ', $r, 2)[1], $results);
            sort($outcomes);

            expect($outcomes)->toBe(['ok', 'stale_write'])
                ->and($versions)->toEqualCanonicalizing($level === 'global' ? [1, 2] : [1]);
        } finally {
            CommittedChild::cleanUp($marker, $cacheDir, [WP09_SETTINGS_RACE_KEY]);
        }
    })->with(['READ COMMITTED', 'REPEATABLE READ'])->with(['global', 'area']);

    it('refuses the override of a target deleted first, and the delete of a target an override took first', function (string $isolation, string $target, string $first): void {
        $marker = CommittedChild::marker();
        $cacheDir = storage_path('framework/cache/test-wp09-settings-race-'.bin2hex(random_bytes(4)));
        $turn = RaceTurn::path();

        try {
            $ids = wp09SettingsFixtures($cacheDir);
            $id = $ids[$target];
            $scope = $target === 'area' ? SettingScope::area($id) : SettingScope::role($id);
            $table = $target === 'area' ? 'areas' : 'roles';

            // Whoever goes first holds its locks for a while inside its transaction; the other starts once the first
            // has written (RaceTurn), not after a fixed head start.
            $hold = fn (Closure $step): mixed => DB::transaction(function () use ($step, $turn): void {
                $step();
                RaceTurn::signal($turn);
                usleep(400_000);
            }, 2);
            $late = function (Closure $step) use ($turn): void {
                RaceTurn::await($turn);
                DB::transaction($step, 2);
            };
            $delete = fn () => DB::table($table)->where('id', $id)->delete();
            $save = fn () => wp09SettingsSave($scope, 44);

            $results = wp09SettingsParallel($isolation, $first === 'delete'
                ? ['delete' => fn () => $hold($delete), 'save' => fn () => $late($save)]
                : ['delete' => fn () => $late($delete), 'save' => fn () => $hold($save)]);

            wp09SettingsConnection('wp09_settings_check');
            $exists = DB::connection('wp09_settings_check')->table($table)->where('id', $id)->exists();
            $overrides = DB::connection('wp09_settings_check')->table('settings')->where('key', WP09_SETTINGS_RACE_KEY)
                ->where('scope_id', $id)->count();
            DB::purge('wp09_settings_check');

            expect($results)->toBe($first === 'delete' ? ['delete ok', 'save refused'] : ['delete refused', 'save ok'])
                ->and([$exists, $overrides])->toBe($first === 'delete' ? [false, 0] : [true, 1]);
        } finally {
            RaceTurn::cleanUp($turn);
            CommittedChild::cleanUp($marker, $cacheDir, [WP09_SETTINGS_RACE_KEY]);
        }
    })->with(['READ COMMITTED', 'REPEATABLE READ'])->with(['area', 'role'])->with(['delete', 'save']);

    it('never stores the value a reader in a transaction saw under the token of a write committed meanwhile (decision 5b)', function (string $isolation): void {
        $marker = CommittedChild::marker();
        $cacheDir = storage_path('framework/cache/test-wp09-settings-race-'.bin2hex(random_bytes(4)));

        try {
            $seen = CommittedChild::run($cacheDir, function () use ($isolation): array {
                $key = WP09_SETTINGS_RACE_KEY;
                SettingsFixtures::definition($key);
                wp09SettingsConnection('wp09_settings_reader', $isolation);
                wp09SettingsConnection('wp09_settings_writer');
                $reader = app()->build(SettingsService::class);
                $writer = app()->build(SettingsService::class)->asSystem();

                // A warm entry under the first token, read outside any transaction.
                $warm = $reader->int($key);

                // The reader's transaction takes its snapshot now, before the writer commits.
                DB::setDefaultConnection('wp09_settings_reader');
                DB::beginTransaction();
                DB::select('SELECT count(*) FROM setting_changes');

                DB::setDefaultConnection('wp09_settings_writer');
                $writer->set($key, 30, SettingScope::global(), 'Committed while the reader is open');

                DB::setDefaultConnection('wp09_settings_reader');
                $inside = $reader->int($key);
                DB::commit();

                DB::setDefaultConnection(CommittedChild::CONNECTION);

                return [
                    'warm' => $warm,
                    'inside_old_snapshot' => $inside,
                    'after' => $reader->int($key),
                    'after_other_request' => app()->build(SettingsService::class)->int($key),
                ];
            });

            // REPEATABLE READ still sees its old snapshot inside; READ COMMITTED sees the commit at its next statement.
            $inside = $isolation === 'REPEATABLE READ' ? 15 : 30;
            expect($seen)->toBe(['warm' => 15, 'inside_old_snapshot' => $inside, 'after' => 30, 'after_other_request' => 30]);
        } finally {
            CommittedChild::cleanUp($marker, $cacheDir, [WP09_SETTINGS_RACE_KEY]);
        }
    })->with(['READ COMMITTED', 'REPEATABLE READ']);
});

describe('Access', function (): void {
    beforeEach(function (): void {
        // The marker first, from the real clock, then the clock frozen at the next whole second: every id the frozen clock
        // makes (the audit rows) then sorts after the marker and the cleanup removes it. Frozen at the start of the current
        // second, with the marker taken after it, those ids sorted before the marker and stayed behind.
        $this->marker = (string) Str::uuid7();
        TestClock::install(CarbonImmutable::now('UTC')->addSecond()->startOfSecond()->format('Y-m-d H:i:s'));
        $this->pdo = wp09AccessPdo();
        // The Actions read settings and the catalogue on their own connections: commit both for the test, delete them after
        // the test transaction has rolled back.
        if ((int) wp09AccessValue($this->pdo, 'SELECT count(*) FROM setting_definitions') === 0) {
            wp09AccessCommitted(fn () => (new SettingDefinitionSeeder)->run());
            $pdo = $this->pdo;
            $this->beforeApplicationDestroyed(fn () => $pdo->exec('DELETE FROM setting_definitions'));
        }
        if ((int) wp09AccessValue($this->pdo, 'SELECT count(*) FROM permissions') === 0) {
            wp09AccessCommitted(fn () => (new PermissionCatalogueSeeder)->run());
        }
        // Who may act is not under test: every catalogue key and a fresh step-up, in every child.
        app()->instance(PermissionLookup::class, new class implements PermissionLookup
        {
            public function permissionsFor(User $user): array
            {
                return array_column(PermissionCatalogueSeeder::matrix(), 'key');
            }
        });
        app()->instance(StepUpGate::class, new class implements StepUpGate
        {
            public function isFresh(): bool
            {
                return true;
            }
        });
    });

    afterEach(function (): void {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        wp09AccessCleanupSince($this->pdo, $this->marker);
    });

    it('Access: SetStaffRoles taking ADM from the last two admins at once leaves one admin', function (string $isolation): void {
        $x = wp09AccessStaff(['ADM'], 'Admin X');
        $y = wp09AccessStaff(['ADM'], 'Admin Y');
        $versions = [AccessFixtures::rolesVersion($x), AccessFixtures::rolesVersion($y)];

        $results = wp09AccessParallel(2, $isolation, function (int $child) use ($x, $y, $versions): void {
            [$actor, $target] = $child === 0 ? [$y, $x] : [$x, $y];
            app(SetStaffRoles::class)->handle(wp09AccessUser($actor->id), wp09AccessUser($target->id), ['OPS'], $versions[$child], 'Race');
        });

        expect($results)->toBe(['last_admin', 'ok'], json_encode($results))
            ->and(wp09AccessEnrolledAdmins($this->pdo, [$x->id, $y->id]))->toBe(1);
    })->with(['READ COMMITTED', 'REPEATABLE READ']);

    it('Access: "X add OPS, remove ADM" against "Y add FIN, remove ADM" on the last two admins: one last_admin, no deadlock', function (string $isolation): void {
        $x = wp09AccessStaff(['ADM'], 'Admin X');
        $y = wp09AccessStaff(['ADM'], 'Admin Y');
        $versions = [AccessFixtures::rolesVersion($x), AccessFixtures::rolesVersion($y)];

        $results = wp09AccessParallel(2, $isolation, function (int $child) use ($x, $y, $versions): void {
            [$actor, $target, $role] = $child === 0 ? [$y, $x, 'OPS'] : [$x, $y, 'FIN'];
            app(SetStaffRoles::class)->handle(wp09AccessUser($actor->id), wp09AccessUser($target->id), [$role], $versions[$child], 'Race');
        });

        expect($results)->toBe(['last_admin', 'ok'], json_encode($results))
            ->and(wp09AccessEnrolledAdmins($this->pdo, [$x->id, $y->id]))->toBe(1);
    })->with(['READ COMMITTED', 'REPEATABLE READ']);

    it('Access: ChangeStaffPhone on an admin against a revoke of the other admin leaves one enrolled admin', function (string $isolation): void {
        $x = wp09AccessStaff(['ADM'], 'Admin X');
        $y = wp09AccessStaff(['ADM'], 'Admin Y');
        // The approver holds ADM but has never enrolled, so it does not count as an admin who can sign in.
        $z = wp09AccessStaff(['ADM'], 'Admin Z');
        wp09AccessCommitted(fn () => AccessFixtures::notEnrolled($z, $x));
        // FIX-1: Y's pending request for X's new number, which Z approves (a consent, no longer a named approver id).
        $approvalId = wp09AccessCommitted(function () use ($x, $y): string {
            $approval = new StaffApproval;
            $approval->forceFill(['action' => StaffApproval::PHONE_CHANGE, 'target_user_id' => $x->id, 'requested_by' => $y->id,
                'payload_hash' => BlindIndex::of(BlindIndex::PHONE, '+8801999999999'), 'new_phone_enc' => '+8801999999999', 'reason' => 'Race',
                'status' => 'pending', 'expires_at' => CarbonImmutable::now()->addHour(), 'created_at' => CarbonImmutable::now(),
                'updated_at' => CarbonImmutable::now()])->save();

            return $approval->id;
        });

        $results = wp09AccessParallel(2, $isolation, function (int $child) use ($x, $y, $z, $approvalId): void {
            if ($child === 0) {
                app(ChangeStaffPhone::class)->handle(wp09AccessUser($y->id), wp09AccessUser($x->id), '01999999999', 'Race',
                    new SecondAdminApproval($approvalId, wp09AccessUser($z->id), StaffApproval::PHONE_CHANGE));
            } else {
                app(RevokeRole::class)->handle(wp09AccessUser($y->id), 'ADM');
            }
        });

        expect(implode(' ', $results))->not->toContain('error:')
            ->and(array_count_values($results)['ok'] ?? 0)->toBe(1, json_encode($results))
            ->and(wp09AccessEnrolledAdmins($this->pdo, [$x->id, $y->id]))->toBe(1);
    })->with(['READ COMMITTED', 'REPEATABLE READ']);

    it('Access: two saves of one role from the same page: the second is stale_write', function (string $isolation): void {
        $actor = wp09AccessStaff(['ADM'], 'Admin');
        $role = Role::query()->where('code', 'OPS')->firstOrFail();
        $version = AccessFixtures::version($role);

        $results = wp09AccessParallel(2, $isolation, function (int $child) use ($actor, $role, $version): void {
            $key = $child === 0 ? 'foundation.backups.read_status' : 'foundation.sample_data.seed';
            app(UpdateRolePermissions::class)->handle(wp09AccessUser($actor->id), Role::query()->findOrFail($role->id), [$key], [], $version, 'Race');
        });

        expect($results)->toBe(['ok', 'stale_write'], json_encode($results));
        // Put OPS back as the matrix has it for the next test (the keys are not OPS's in the matrix).
        $this->pdo->exec("DELETE FROM role_permissions WHERE role_id = '{$role->id}' AND permission_id IN (SELECT id FROM permissions WHERE key IN ('foundation.backups.read_status', 'foundation.sample_data.seed'))");
    })->with(['READ COMMITTED', 'REPEATABLE READ']);

    it('Access: two saves of one staff profile from the same page: the second is stale_write', function (string $isolation): void {
        $actor = wp09AccessStaff(['ADM'], 'Admin');
        $target = wp09AccessStaff(['OPS'], 'Old Name');
        $version = AccessFixtures::profileVersion($target);

        $results = wp09AccessParallel(2, $isolation, function (int $child) use ($actor, $target, $version): void {
            app(UpdateStaffProfile::class)->handle(wp09AccessUser($actor->id), wp09AccessUser($target->id), "Name {$child}", null, $version, 'Race');
        });

        expect($results)->toBe(['ok', 'stale_write'], json_encode($results));
    })->with(['READ COMMITTED', 'REPEATABLE READ']);

    it('Access: a custom role delete against a setting scoped to that role: one wins, never a setting naming a gone role', function (string $isolation): void {
        $actor = wp09AccessStaff(['ADM'], 'Admin');
        $role = wp09AccessCommitted(fn (): Role => AccessFixtures::customRole('FIN', 'FINRACE'));

        $results = wp09AccessParallel(2, $isolation, function (int $child) use ($actor, $role): void {
            if ($child === 0) {
                app(DeleteCustomRole::class)->handle(wp09AccessUser($actor->id), Role::query()->findOrFail($role->id), 'Race');
            } else {
                app(SettingsService::class)->asSystem()->set('sessions.staff_idle_minutes', 20, SettingScope::role($role->id), 'Race');
            }
        });

        $roleLeft = (int) wp09AccessValue($this->pdo, 'SELECT count(*) FROM roles WHERE id = ?', [$role->id]);
        $settings = (int) wp09AccessValue($this->pdo, "SELECT count(*) FROM settings WHERE scope_type = 'role' AND scope_id = ?", [$role->id]);
        expect(implode(' ', $results))->not->toContain('error:')
            ->and(array_count_values($results)['ok'] ?? 0)->toBe(1, json_encode($results))
            ->and([$roleLeft, $settings])->toBeIn([[1, 1], [0, 0]]);
        $this->pdo->exec("SET session_replication_role = replica; DELETE FROM settings WHERE scope_id = '{$role->id}'; DELETE FROM setting_changes WHERE scope_id = '{$role->id}'; SET session_replication_role = DEFAULT");
    })->with(['READ COMMITTED', 'REPEATABLE READ']);
});

describe('Rules', function (): void {
    beforeEach(function (): void {
        $this->a = wp09RulesConnection('wp09_rules_a');
        wp09RulesSweep($this->a);
        $this->ids = wp09RulesSeed($this->a);
        $this->alerts = fn (): int => (int) wp09RulesValue($this->a, 'SELECT count(*) FROM critical_alerts WHERE rule_id = ?', [$this->ids['rule']]);
        $this->status = fn (string $set): string => (string) wp09RulesValue($this->a, 'SELECT status FROM rule_sets WHERE id = ?', [$set]);
    });

    afterEach(function (): void {
        wp09RulesSweep($this->a);
        DB::purge('wp09_rules_a');
    });

    it('alert first, publish second at READ COMMITTED: the publish waits, then both commit', function (): void {
        $result = wp09RulesTwoWriters($this->a, wp09RulesAlertSql($this->ids, 0), wp09RulesPublishSql($this->ids), 'READ COMMITTED');

        expect($result)->toBe(['first' => null, 'second' => null, 'waited' => true])
            ->and(($this->alerts)())->toBe(1)
            ->and(($this->status)($this->ids['active']))->toBe('retired')
            ->and(($this->status)($this->ids['next']))->toBe('active');
    });

    it('alert first, publish second at REPEATABLE READ: the publish waits, then gets 40001 and changes nothing', function (): void {
        $result = wp09RulesTwoWriters($this->a, wp09RulesAlertSql($this->ids, 0), wp09RulesPublishSql($this->ids), 'REPEATABLE READ');

        expect($result['first'])->toBeNull()
            ->and($result['waited'])->toBeTrue()
            ->and($result['second'])->toContain('could not serialize access')
            ->and(($this->alerts)())->toBe(1)
            ->and(($this->status)($this->ids['active']))->toBe('active')
            ->and(($this->status)($this->ids['next']))->toBe('in_review');
    });

    it('publish first, alert second at READ COMMITTED: the alert waits, then is refused because its set is retired', function (): void {
        $result = wp09RulesTwoWriters($this->a, wp09RulesPublishSql($this->ids), wp09RulesAlertSql($this->ids, 0), 'READ COMMITTED');

        expect($result['first'])->toBeNull()
            ->and($result['waited'])->toBeTrue()
            ->and($result['second'])->toContain('critical_alerts_rule_active_guard')
            ->and(($this->alerts)())->toBe(0)
            ->and(($this->status)($this->ids['active']))->toBe('retired');
    });

    it('publish first, alert second at REPEATABLE READ: the alert waits, then gets 40001', function (): void {
        $result = wp09RulesTwoWriters($this->a, wp09RulesPublishSql($this->ids), wp09RulesAlertSql($this->ids, 0), 'REPEATABLE READ');

        expect($result['first'])->toBeNull()
            ->and($result['waited'])->toBeTrue()
            ->and($result['second'])->toContain('could not serialize access')
            ->and(($this->alerts)())->toBe(0)
            ->and(($this->status)($this->ids['next']))->toBe('active');
    });

    it('two alerts at once at READ COMMITTED: the second waits, then both commit', function (): void {
        $result = wp09RulesTwoWriters($this->a, wp09RulesAlertSql($this->ids, 0), wp09RulesAlertSql($this->ids, 1), 'READ COMMITTED');

        expect($result)->toBe(['first' => null, 'second' => null, 'waited' => true])
            ->and(($this->alerts)())->toBe(2);
    });

    it('two alerts at once at REPEATABLE READ: the second waits, then gets 40001 (WP-18 retries it)', function (): void {
        $result = wp09RulesTwoWriters($this->a, wp09RulesAlertSql($this->ids, 0), wp09RulesAlertSql($this->ids, 1), 'REPEATABLE READ');

        expect($result['first'])->toBeNull()
            ->and($result['waited'])->toBeTrue()
            ->and($result['second'])->toContain('could not serialize access')
            ->and(($this->alerts)())->toBe(1);
    });
});

describe('Content', function (): void {
    it('lets exactly one of two coverage saves, or two renames, of one area from the same page through', function (string $isolation, string $what): void {
        $marker = CommittedChild::marker();
        $cacheDir = storage_path('framework/cache/test-wp09-content-race-'.bin2hex(random_bytes(4)));

        try {
            $ids = wp09ContentFixtures($cacheDir);
            $page = (string) ETag::of('areas', $ids['upazila']);
            $save = $what === 'coverage'
                ? fn (bool $on) => app(SetCoverage::class)->handle([['area_id' => $ids['upazila'], 'in_coverage' => $on, 'version' => $page]], 'Race')
                : fn (bool $on) => app(UpdateArea::class)->handle($ids['upazila'], ['name_bn' => 'নাম', 'name_en' => $on ? 'On' : 'Off', 'sort' => 1], $page, 'Race');

            $results = wp09ContentParallel($isolation, $ids['user'], [
                'first' => fn () => $save(false),
                'second' => fn () => $save(false),
            ]);

            $outcomes = array_map(fn (string $r): string => explode(' ', $r, 2)[1], $results);
            sort($outcomes);
            $audits = wp09ContentCheck()->table('audit_logs')->where('subject_id', $ids['upazila'])->count();
            DB::purge('wp09_content_check');

            expect($outcomes)->toBe(['ok', 'stale_write'])
                ->and($audits)->toBe(1);
        } finally {
            CommittedChild::cleanUp($marker, $cacheDir, [WP09_CONTENT_RACE_KEY]);
        }
    })->with(['READ COMMITTED', 'REPEATABLE READ'])->with(['coverage', 'rename']);

    it('lets a coverage save wait for, or retry after, a partner write naming that upazila; both commit', function (string $isolation): void {
        $marker = CommittedChild::marker();
        $cacheDir = storage_path('framework/cache/test-wp09-content-race-'.bin2hex(random_bytes(4)));
        $turn = RaceTurn::path();

        try {
            $ids = wp09ContentFixtures($cacheDir);

            // The partner write goes first and holds its locks; the coverage save starts once it has written (RaceTurn).
            $results = wp09ContentParallel($isolation, $ids['user'], [
                'partner' => fn () => DB::transaction(function () use ($ids, $turn): void {
                    Partner::factory()->create(['areas_served' => [$ids['upazila']]]);
                    RaceTurn::signal($turn);
                    usleep(400_000);
                }),
                'coverage' => function () use ($ids, $turn): void {
                    RaceTurn::await($turn);
                    app(SetCoverage::class)->handle([['area_id' => $ids['upazila'], 'in_coverage' => false, 'version' => (string) ETag::of('areas', $ids['upazila'])]], 'Race');
                },
            ]);

            $check = wp09ContentCheck();
            $state = [
                (bool) $check->table('areas')->where('id', $ids['upazila'])->value('in_coverage'),
                (bool) $check->table('areas')->where('id', $ids['district'])->value('in_coverage'),
                $check->table('partners')->whereRaw('areas_served @> ARRAY[?]::uuid[]', [$ids['upazila']])->count(),
            ];
            DB::purge('wp09_content_check');

            expect($results)->toBe(['coverage ok', 'partner ok'])
                ->and($state)->toBe([false, false, 1]);
        } finally {
            RaceTurn::cleanUp($turn);
            CommittedChild::cleanUp($marker, $cacheDir, [WP09_CONTENT_RACE_KEY]);
        }
    })->with(['READ COMMITTED', 'REPEATABLE READ']);

    it('refuses the override of an area DeleteArea removed first, and the delete of an area an override took first', function (string $isolation, string $first): void {
        $marker = CommittedChild::marker();
        $cacheDir = storage_path('framework/cache/test-wp09-content-race-'.bin2hex(random_bytes(4)));
        $turn = RaceTurn::path();

        try {
            $ids = wp09ContentFixtures($cacheDir);
            $id = $ids['upazila'];

            // Whoever goes first holds its locks inside its transaction for a while; the other starts once the first
            // has written (RaceTurn), not after a fixed head start.
            $delete = fn (bool $hold) => DB::transaction(function () use ($id, $hold, $turn): void {
                app(DeleteArea::class)->handle($id, 'Race delete');
                if ($hold) {
                    RaceTurn::signal($turn);
                    usleep(400_000);
                }
            }, 2);
            $save = fn (bool $hold) => DB::transaction(function () use ($id, $hold, $turn): void {
                app(SettingsService::class)->asSystem()->set(WP09_CONTENT_RACE_KEY, 44, SettingScope::area($id), 'Race save');
                if ($hold) {
                    RaceTurn::signal($turn);
                    usleep(400_000);
                }
            }, 2);
            $late = function (Closure $step) use ($turn): void {
                RaceTurn::await($turn);
                $step(false);
            };

            $results = wp09ContentParallel($isolation, $ids['user'], $first === 'delete'
                ? ['delete' => fn () => $delete(true), 'save' => fn () => $late($save)]
                : ['delete' => fn () => $late($delete), 'save' => fn () => $save(true)]);

            $check = wp09ContentCheck();
            $state = [
                $check->table('areas')->where('id', $id)->exists(),
                $check->table('settings')->where('key', WP09_CONTENT_RACE_KEY)->where('scope_id', $id)->count(),
                $check->table('audit_logs')->where('action', 'area.deleted')->where('subject_id', $id)->count(),
            ];
            DB::purge('wp09_content_check');

            expect($results)->toBe($first === 'delete' ? ['delete ok', 'save refused'] : ['delete refused', 'save ok'])
                ->and($state)->toBe($first === 'delete' ? [false, 0, 1] : [true, 1, 0]);
        } finally {
            RaceTurn::cleanUp($turn);
            CommittedChild::cleanUp($marker, $cacheDir, [WP09_CONTENT_RACE_KEY]);
        }
    })->with(['READ COMMITTED', 'REPEATABLE READ'])->with(['delete', 'save']);
});

describe('Cms', function (): void {
    it('lets exactly one of two saves of the same next version through; the other is stale_write', function (string $isolation): void {
        $marker = CommittedChild::marker();
        $cacheDir = storage_path('framework/cache/test-wp09-cms-race-'.bin2hex(random_bytes(4)));

        try {
            $ids = wp09CmsRaceFixtures($cacheDir);

            $results = wp09CmsRaceParallel($isolation, $ids['user'], [
                'first' => fn () => app(SaveCmsDraft::class)->handle($ids['bn'], 1, wp09CmsRaceDraft('First'), $ids['user']),
                'second' => fn () => app(SaveCmsDraft::class)->handle($ids['bn'], 1, wp09CmsRaceDraft('Second'), $ids['user']),
            ]);

            $outcomes = array_map(fn (string $r): string => explode(' ', $r, 2)[1], $results);
            sort($outcomes);
            $check = wp09CmsRaceCheck();
            $versions = $check->table('cms_entry_versions')->where('entry_id', $ids['bn'])->orderBy('version')->pluck('version')->all();
            $audits = $check->table('audit_logs')->where('subject_id', $ids['bn'])->where('action', 'cms.version_saved')->count();
            DB::purge('wp09_cms_race_check');

            expect($outcomes)->toBe(['ok', 'stale_write'])
                ->and($versions)->toBe([1, 2])
                ->and($audits)->toBe(1);
        } finally {
            CommittedChild::cleanUp($marker, $cacheDir);
        }
    })->with(['READ COMMITTED', 'REPEATABLE READ']);

    it('never lets a publish naming a picture and the delete of that picture both pass', function (string $isolation, string $first): void {
        $marker = CommittedChild::marker();
        $cacheDir = storage_path('framework/cache/test-wp09-cms-race-'.bin2hex(random_bytes(4)));
        $turn = RaceTurn::path();

        try {
            $ids = wp09CmsRaceFixtures($cacheDir);

            // Whoever goes first holds its locks inside its transaction for a while; the other starts once the first
            // has written (RaceTurn), not after a fixed head start.
            $publish = fn (bool $hold) => DB::transaction(function () use ($ids, $hold, $turn): void {
                app(PublishCmsVersion::class)->handle($ids['en'], $ids['imageVersion']);
                if ($hold) {
                    RaceTurn::signal($turn);
                    usleep(400_000);
                }
            }, 2);
            $delete = fn (bool $hold) => DB::transaction(function () use ($ids, $hold, $turn): void {
                app(DeleteCmsImage::class)->handle($ids['file'], 'Race delete');
                if ($hold) {
                    RaceTurn::signal($turn);
                    usleep(400_000);
                }
            }, 2);

            $results = wp09CmsRaceParallel($isolation, $ids['user'], [
                'publish' => function () use ($publish, $first, $turn): void {
                    if ($first !== 'publish') {
                        RaceTurn::await($turn);
                    }
                    $publish($first === 'publish');
                },
                'delete' => function () use ($delete, $first, $turn): void {
                    if ($first !== 'delete') {
                        RaceTurn::await($turn);
                    }
                    $delete($first === 'delete');
                },
            ]);

            $check = wp09CmsRaceCheck();
            $published = $check->table('cms_entries')->where('id', $ids['en'])->value('published_version_id');
            $deleted = $check->table('files')->where('id', $ids['file'])->value('deleted_at');
            DB::purge('wp09_cms_race_check');

            $expected = $first === 'publish' ? ['delete refused', 'publish ok'] : ['delete ok', 'publish refused'];
            expect($results)->toBe($expected)
                ->and($published !== null && $deleted !== null)->toBeFalse();
        } finally {
            RaceTurn::cleanUp($turn);
            CommittedChild::cleanUp($marker, $cacheDir);
        }
    })->with(['READ COMMITTED', 'REPEATABLE READ'])->with(['publish', 'delete']);

    it('lets two order saves from the bn and the en row wait for each other: one passes, one is stale_write, no deadlock', function (string $isolation): void {
        $marker = CommittedChild::marker();
        $cacheDir = storage_path('framework/cache/test-wp09-cms-race-'.bin2hex(random_bytes(4)));

        try {
            $ids = wp09CmsRaceFixtures($cacheDir);
            $bnPage = (string) ETag::of('cms_entries', $ids['bn']);
            $enPage = (string) ETag::of('cms_entries', $ids['en']);

            $results = wp09CmsRaceParallel($isolation, $ids['user'], [
                'bn' => fn () => app(SetCmsEntryOrder::class)->handle($ids['bn'], 10, $bnPage),
                'en' => fn () => app(SetCmsEntryOrder::class)->handle($ids['en'], 20, $enPage),
            ]);

            $outcomes = array_map(fn (string $r): string => explode(' ', $r, 2)[1], $results);
            sort($outcomes);
            $check = wp09CmsRaceCheck();
            $sorts = $check->table('cms_entries')->whereIn('id', [$ids['bn'], $ids['en']])->pluck('sort')->unique()->values()->all();
            DB::purge('wp09_cms_race_check');

            expect($outcomes)->toBe(['ok', 'stale_write'])
                ->and($sorts)->toHaveCount(1)
                ->and($sorts[0])->toBeIn([10, 20]);
        } finally {
            CommittedChild::cleanUp($marker, $cacheDir);
        }
    })->with(['READ COMMITTED', 'REPEATABLE READ']);
});
