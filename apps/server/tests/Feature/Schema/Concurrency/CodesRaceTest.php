<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Modules\Foundation\Actions\ConsumeTicket;
use App\Modules\Foundation\Actions\VerifyCode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PgSql\Connection;

/*
 * WP-07 group A races (plan-WP-07 decisions 5 and 9, Proof "races"): two writers send the SAME statements the
 * Actions send (VerifyCode and ConsumeTicket expose them), at READ COMMITTED and REPEATABLE READ, with real commits on
 * two connections. Schedule of the WP-04 ConcurrencyTest: the SECOND writer takes its snapshot first; the FIRST writer
 * writes and holds its row lock; the second sends its statement while the first is open (it must wait inside
 * PostgreSQL); the first commits; the second finishes. The database alone must hold each rule: exactly one writer
 * changes the row (the loser's conditional UPDATE matches no row at READ COMMITTED, or gets a serialization failure
 * at REPEATABLE READ). Fixtures are committed; every row made is removed at the end by its UUIDv7 key.
 * Helpers are codes-prefixed copies of the WP-04 ones (Pest helpers are global functions, one name per suite).
 */

function codesRacePdo(): PDO
{
    $default = config('database.default');
    config(['database.connections.codes_race_a' => config("database.connections.{$default}")]);
    DB::purge('codes_race_a');
    $pdo = DB::connection('codes_race_a')->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

function codesRaceAsyncOpen(): Connection
{
    /** @var array{host: string, port: int|string, database: string, username: string, password: string|null} $config */
    $config = config('database.connections.codes_race_a');
    $value = fn (mixed $part): string => "'".addcslashes((string) $part, "'\\")."'";
    $connection = pg_connect(sprintf('host=%s port=%s dbname=%s user=%s password=%s connect_timeout=5',
        $value($config['host']), $value($config['port']), $value($config['database']), $value($config['username']),
        $value($config['password'] ?? '')), PGSQL_CONNECT_FORCE_NEW);
    if ($connection === false) {
        throw new RuntimeException('codesRaceAsyncOpen: no connection');
    }

    return $connection;
}

/** @return array{rows: int, error: ?string} */
function codesRaceAsyncCollect(Connection $connection): array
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

function codesRaceAsyncRun(Connection $connection, string $sql): ?string
{
    pg_send_query($connection, $sql);

    return codesRaceAsyncCollect($connection)['error'];
}

/** `?` placeholders (PDO) -> `$1, $2, ...` (libpq). The statements hold no `?` inside literals. */
function codesRaceNumbered(string $sql): string
{
    $n = 0;

    return (string) preg_replace_callback('/\?/', function () use (&$n): string {
        return '$'.(++$n);
    }, $sql);
}

/**
 * @param  array{0: string, 1: list<mixed>}  $first
 * @param  array{0: string, 1: list<mixed>}  $second
 * @return array{first: array{rows: int, error: ?string}, second: array{rows: int, error: ?string}, waited: bool}
 */
function codesRaceTwoWriters(PDO $pdo, array $first, array $second, string $isolation): array
{
    $async = codesRaceAsyncOpen();
    $pdo->exec("SET lock_timeout = '5s'");
    try {
        codesRaceAsyncRun($async, "SET lock_timeout = '5s'");
        codesRaceAsyncRun($async, "BEGIN ISOLATION LEVEL {$isolation}");
        codesRaceAsyncRun($async, 'SELECT 1'); // the second writer's snapshot is taken here, before the first writes

        $firstOutcome = ['rows' => 0, 'error' => null];
        $pdo->beginTransaction();
        try {
            $pdo->exec("SET TRANSACTION ISOLATION LEVEL {$isolation}");
            $statement = $pdo->prepare($first[0]);
            $statement->execute($first[1]);
            $firstOutcome['rows'] = count($statement->fetchAll());
        } catch (PDOException $e) {
            $firstOutcome['error'] = $e->getMessage();
            $pdo->rollBack();
        }

        pg_send_query_params($async, codesRaceNumbered($second[0]), $second[1]);
        usleep(150_000);
        $waited = pg_connection_busy($async);

        if ($firstOutcome['error'] === null) {
            try {
                $pdo->commit();
            } catch (PDOException $e) {
                $firstOutcome['error'] = $e->getMessage();
            }
        }

        $secondOutcome = codesRaceAsyncCollect($async);
        if ($secondOutcome['error'] === null) {
            $secondOutcome['error'] = codesRaceAsyncRun($async, 'COMMIT');
        } else {
            codesRaceAsyncRun($async, 'ROLLBACK');
        }

        return ['first' => $firstOutcome, 'second' => $secondOutcome, 'waited' => $waited];
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $pdo->exec("SET lock_timeout = '0'");
        pg_close($async);
    }
}

/** Exactly one writer changed the row; the other matched nothing or lost on serialization. */
function codesRaceOneWins(array $outcome): void
{
    $winners = array_filter([$outcome['first'], $outcome['second']], fn (array $side): bool => $side['error'] === null && $side['rows'] === 1);
    $losers = array_filter([$outcome['first'], $outcome['second']], fn (array $side): bool => ($side['error'] === null && $side['rows'] === 0)
        || ($side['error'] !== null && str_contains($side['error'], 'could not serialize')));

    expect($winners)->toHaveCount(1, 'outcome: '.json_encode($outcome))
        ->and($losers)->toHaveCount(1, 'outcome: '.json_encode($outcome));
}

function codesRaceValue(PDO $pdo, string $sql, array $params = []): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
}

function codesRaceCleanupSince(PDO $pdo, string $marker): void
{
    $pdo->exec("SET lock_timeout = '0'");
    foreach (['auth_tickets', 'otp_codes'] as $table) {
        $pdo->prepare("DELETE FROM {$table} WHERE id >= ?::uuid")->execute([$marker]);
    }
}

/** A committed live code with $attempts wrong tries already. */
function codesRaceCode(PDO $pdo, int $attempts = 0): string
{
    $id = (string) Str::uuid7();
    $pdo->prepare("INSERT INTO otp_codes (id, phone_hash, purpose, audience, code_hash, attempts, expires_at)
        VALUES (?, ?::bytea, 'sign_in', 'patient', ?, ?, now() + interval '5 minutes')")
        ->execute([$id, Bytea::literal(BlindIndex::of(BlindIndex::PHONE, '+88017'.random_int(10000000, 99999999))), str_repeat('a', 64), $attempts]);

    return $id;
}

/** A committed live sign-up ticket (no account yet, so no user fixture is needed). */
function codesRaceTicket(PDO $pdo): string
{
    $id = (string) Str::uuid7();
    $pdo->prepare("INSERT INTO auth_tickets (id, ticket_hash, kind, phone_hash, account_kind, surface, expires_at)
        VALUES (?, ?::bytea, 'sign_up', ?::bytea, 'patient', 'patient_web', now() + interval '30 minutes')")
        ->execute([$id, Bytea::literal(random_bytes(32)), Bytea::literal(BlindIndex::of(BlindIndex::PHONE, '+8801712345678'))]);

    return $id;
}

beforeEach(function (): void {
    $this->pdo = codesRacePdo();
    $this->marker = (string) Str::uuid7();
    $this->now = CarbonImmutable::parse((string) codesRaceValue($this->pdo, 'SELECT now()'))->utc();
});

afterEach(function (): void {
    if ($this->pdo->inTransaction()) {
        $this->pdo->rollBack();
    }
    codesRaceCleanupSince($this->pdo, $this->marker);
});

it('SignIn: consumes a right code once when two requests send it together (decision 5)', function (string $isolation): void {
    $id = codesRaceCode($this->pdo);

    $outcome = codesRaceTwoWriters($this->pdo,
        VerifyCode::consumeStatement($id, $this->now, 5),
        VerifyCode::consumeStatement($id, $this->now->addSecond(), 5), $isolation);

    codesRaceOneWins($outcome);
    expect($outcome['waited'])->toBeTrue()
        ->and(codesRaceValue($this->pdo, 'SELECT consumed_at IS NOT NULL FROM otp_codes WHERE id = ?', [$id]))->toBeTrue();
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('SignIn: never counts the wrong tries of a code past otp.max_attempts (decision 5)', function (string $isolation): void {
    $id = codesRaceCode($this->pdo, attempts: 4);

    $outcome = codesRaceTwoWriters($this->pdo,
        VerifyCode::countWrongStatement($id, $this->now, 5),
        VerifyCode::countWrongStatement($id, $this->now, 5), $isolation);

    codesRaceOneWins($outcome);
    expect($outcome['waited'])->toBeTrue()
        ->and((int) codesRaceValue($this->pdo, 'SELECT attempts FROM otp_codes WHERE id = ?', [$id]))->toBe(5)
        ->and(codesRaceValue($this->pdo, 'SELECT consumed_at IS NOT NULL FROM otp_codes WHERE id = ?', [$id]))->toBeTrue();
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('SignIn: a wrong try racing the right code leaves the code either consumed or counted, never both passed and open', function (string $isolation): void {
    $id = codesRaceCode($this->pdo, attempts: 4);

    $outcome = codesRaceTwoWriters($this->pdo,
        VerifyCode::countWrongStatement($id, $this->now, 5),
        VerifyCode::consumeStatement($id, $this->now, 5), $isolation);

    // The wrong try used the last attempt and voided the code first: the right code may not pass after it.
    expect($outcome['first']['rows'])->toBe(1)
        ->and($outcome['second']['rows'])->toBe(0)
        ->and((int) codesRaceValue($this->pdo, 'SELECT attempts FROM otp_codes WHERE id = ?', [$id]))->toBe(5);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('SignIn: consumes a ticket once when two requests present it together (decision 9)', function (string $isolation): void {
    $id = codesRaceTicket($this->pdo);

    $outcome = codesRaceTwoWriters($this->pdo,
        ConsumeTicket::consumeStatement($id, $this->now),
        ConsumeTicket::consumeStatement($id, $this->now->addSecond()), $isolation);

    codesRaceOneWins($outcome);
    expect($outcome['waited'])->toBeTrue()
        ->and(codesRaceValue($this->pdo, 'SELECT consumed_at IS NOT NULL FROM auth_tickets WHERE id = ?', [$id]))->toBeTrue();
})->with(['READ COMMITTED', 'REPEATABLE READ']);
