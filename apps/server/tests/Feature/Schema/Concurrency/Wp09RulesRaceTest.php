<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PgSql\Connection;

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
function wp09RulesAsyncOpen(string $name): Connection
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
function wp09RulesAsyncCollect(Connection $connection): ?string
{
    $error = null;
    while (($result = pg_get_result($connection)) !== false) {
        if ($error === null && pg_result_status($result) === PGSQL_FATAL_ERROR) {
            $error = pg_result_error($result);
        }
    }

    return $error;
}

function wp09RulesAsyncRun(Connection $connection, string $sql): ?string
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
        $observations[] = (string) wp09RulesValue($pdo, "INSERT INTO observations (person_id, code, label, value_num, unit, source, observed_at, entered_by)
            VALUES (?, 'potassium', 'Potassium', 7.1, 'mmol/L', 'doctor', now(), ?) RETURNING id", [$person, $user]);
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
