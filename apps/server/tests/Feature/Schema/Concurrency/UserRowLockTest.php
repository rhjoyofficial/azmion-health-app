<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Time\TestClock;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\TicketKind;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FactorsFixtures;

/*
 * WP-07 verifier round 4, R4-M1: what the row lock on a `users` row does and does not do, shown with two real
 * connections (no fork: connection A holds the lock in an open transaction, connection B tries).
 *
 * The lock is taken through two doors: SecondStepLock::lockUser() (about twenty Actions) and the trigger function
 * foundation_lock_user_row() on user_two_factor and user_roles. Both are a no-op UPDATE of the user row, because a
 * guard that only locks fails at REPEATABLE READ (CLAUDE.md, plan-WP-07 R17). What every caller relies on:
 * - one holder at a time: a second lock, and any other UPDATE of that user row, waits;
 * - at REPEATABLE READ a waiter whose view is older than the holder's commit is ended (40001), never let through.
 * What it must NOT do (R4-M1): keep other transactions from writing a row that REFERENCES the user. The foreign-key
 * check takes FOR KEY SHARE on the user row; a no-op UPDATE that names the key column takes the full row lock, and
 * then a path that holds a code row or a request row and writes such a row closes a deadlock with the phone move.
 *
 * Fixtures are committed through connection A and removed at the end by their UUIDv7 key.
 */

const USER_ROW_LOCK_A = 'user_row_lock_a';
const USER_ROW_LOCK_B = 'user_row_lock_b';

/** $work with $connection as the default one: the Actions and models use the DB facade. */
function userRowLockOn(string $connection, Closure $work): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection($connection);
    try {
        return $work();
    } finally {
        DB::setDefaultConnection($default);
    }
}

/**
 * Runs $try on connection B. Returns null when it went through, else the SQLSTATE. lock_timeout ends only a statement
 * that WAITS for a lock for that long (55P03); one that waits for nothing is never ended by it, however slow the PC.
 */
function userRowLockTry(Closure $try, string $begin = 'BEGIN'): ?string
{
    $b = DB::connection(USER_ROW_LOCK_B);
    $b->unprepared($begin);
    $b->unprepared("SET LOCAL lock_timeout = '500ms'");
    try {
        userRowLockOn(USER_ROW_LOCK_B, $try);

        return null;
    } catch (QueryException $e) {
        return (string) $e->getCode();
    } finally {
        $b->unprepared('ROLLBACK');
    }
}

/** A row of $table that references the user, written the way the app writes it. */
function userRowLockInsert(string $table, string $userId): void
{
    $now = CarbonImmutable::now('UTC');
    $hash = BlindIndex::of(BlindIndex::PHONE, '+88017'.random_int(10000000, 99999999));
    match ($table) {
        'auth_events' => app(SecondStepLock::class)->event($userId, 'code_voided', 'code'),
        'phone_change_requests' => (new PhoneChangeRequest)->forceFill(['user_id' => $userId, 'old_phone_hash' => $hash,
            'new_phone_hash' => BlindIndex::of(BlindIndex::PHONE, '+88018'.random_int(10000000, 99999999)),
            'method' => 'old_and_new_codes', 'status' => 'pending'])->save(),
        'auth_tickets' => app(IssueTicket::class)->handle(TicketKind::PhoneChange, Surface::PatientApp, $hash, 'patient', $userId),
        'device_sessions' => DeviceSession::query()->create(['user_id' => $userId, 'app' => 'patient_app', 'platform' => 'android',
            'device_name' => 'Race phone', 'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now]),
    };
}

beforeEach(function (): void {
    TestClock::install(CarbonImmutable::now('UTC')->startOfSecond()->format('Y-m-d H:i:s'));
    $settings = config('database.connections.'.config('database.default'));
    foreach ([USER_ROW_LOCK_A, USER_ROW_LOCK_B] as $name) {
        config(["database.connections.{$name}" => $settings]);
        DB::purge($name);
    }
    $this->marker = (string) Str::uuid7();
    $a = DB::connection(USER_ROW_LOCK_A);
    $this->since = (string) $a->scalar('SELECT clock_timestamp()');
    // The settings are read on connection B too: the catalogue is committed for the test when none is, and removed
    // after RefreshDatabase's rollback has let go of the rows.
    $seed = (int) $a->scalar('SELECT count(*) FROM setting_definitions') === 0;
    if ($seed) {
        $this->beforeApplicationDestroyed(function (): void {
            DB::connection(USER_ROW_LOCK_A)->statement('DELETE FROM setting_definitions');
            DB::purge(USER_ROW_LOCK_A);
        });
    }
    $this->user = userRowLockOn(USER_ROW_LOCK_A, fn (): string => $a->transaction(function () use ($seed): string {
        if ($seed) {
            (new SettingDefinitionSeeder)->run();
        }

        return FactorsFixtures::user(['PAT'])->id;
    }));
});

afterEach(function (): void {
    foreach ([USER_ROW_LOCK_B, USER_ROW_LOCK_A] as $name) {
        while (DB::connection($name)->transactionLevel() > 0) {
            DB::connection($name)->rollBack();
        }
    }
    $pdo = DB::connection(USER_ROW_LOCK_A)->getPdo();
    $pdo->exec('SET session_replication_role = replica');
    $tables = $pdo->query("SELECT c.relname FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.atttypid = 'uuid'::regtype
        WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        $pdo->prepare("DELETE FROM \"{$table}\" WHERE id >= ?::uuid")->execute([$this->marker]);
    }
    $pdo->prepare('DELETE FROM audit_logs WHERE created_at >= ?::timestamptz')->execute([$this->since]);
    $pdo->exec('SET session_replication_role = DEFAULT');
    DB::purge(USER_ROW_LOCK_B);
    DB::purge(USER_ROW_LOCK_A);
});

it('SignIn: while lockUser holds the user row, another transaction can write a row that references the user (R4-M1)', function (string $table): void {
    $user = $this->user;
    DB::connection(USER_ROW_LOCK_A)->beginTransaction();
    userRowLockOn(USER_ROW_LOCK_A, fn () => app(SecondStepLock::class)->lockUser($user));

    // null = written without waiting; 55P03 = it waited for the user row until the lock wait ran out.
    expect(userRowLockTry(fn () => userRowLockInsert($table, $user)))->toBeNull();
})->with(['auth_events', 'phone_change_requests', 'auth_tickets', 'device_sessions']);

it('SignIn: while a change of the two-step row holds the user row through its trigger, a row that references the user can be written (R4-M1)', function (): void {
    $user = $this->user;
    $a = DB::connection(USER_ROW_LOCK_A);
    $a->beginTransaction();
    // BEFORE UPDATE OF enabled: a_user_lock_user_two_factor runs foundation_lock_user_row().
    expect($a->update('UPDATE user_two_factor SET enabled = enabled WHERE user_id = ?', [$user]))->toBe(1);

    expect(userRowLockTry(fn () => userRowLockInsert('auth_events', $user)))->toBeNull();
});

it('SignIn: the user row lock still lets one holder in at a time, through both doors', function (string $holder): void {
    $user = $this->user;
    $a = DB::connection(USER_ROW_LOCK_A);
    $a->beginTransaction();
    if ($holder === 'lockUser') {
        userRowLockOn(USER_ROW_LOCK_A, fn () => app(SecondStepLock::class)->lockUser($user));
    } else {
        $a->update('UPDATE user_two_factor SET enabled = enabled WHERE user_id = ?', [$user]);
    }

    // A second lockUser, the trigger door, and any other UPDATE of the user row (a sign-in's last_login_at, a staff
    // lock's status) all wait: 55P03 is the lock wait running out.
    expect(userRowLockTry(fn () => app(SecondStepLock::class)->lockUser($user)))->toBe('55P03')
        ->and(userRowLockTry(fn () => DB::update('UPDATE user_two_factor SET enabled = enabled WHERE user_id = ?', [$user])))->toBe('55P03')
        ->and(userRowLockTry(fn () => DB::update('UPDATE users SET last_login_at = now() WHERE id = ?', [$user])))->toBe('55P03')
        ->and(userRowLockTry(fn () => DB::update("UPDATE users SET status = 'locked' WHERE id = ?", [$user])))->toBe('55P03');

    // Released: the next one gets it at once.
    $a->rollBack();
    expect(userRowLockTry(fn () => app(SecondStepLock::class)->lockUser($user)))->toBeNull();
})->with(['lockUser', 'trigger']);

it('SignIn: at REPEATABLE READ a waiter whose view is older than the holder\'s commit is ended, never let through (R17)', function (string $holder): void {
    $user = $this->user;
    $a = DB::connection(USER_ROW_LOCK_A);
    $b = DB::connection(USER_ROW_LOCK_B);

    // B takes its view first, then A locks and commits, then B asks for the lock.
    $b->unprepared('BEGIN ISOLATION LEVEL REPEATABLE READ');
    $b->scalar('SELECT count(*) FROM users WHERE id = ?', [$user]);
    $a->transaction(function () use ($a, $holder, $user): void {
        if ($holder === 'lockUser') {
            userRowLockOn(USER_ROW_LOCK_A, fn () => app(SecondStepLock::class)->lockUser($user));
        } else {
            $a->update('UPDATE user_two_factor SET enabled = enabled WHERE user_id = ?', [$user]);
        }
    });

    $state = null;
    try {
        userRowLockOn(USER_ROW_LOCK_B, fn () => app(SecondStepLock::class)->lockUser($user));
    } catch (QueryException $e) {
        $state = (string) $e->getCode();
    } finally {
        $b->unprepared('ROLLBACK');
    }

    // 40001: "could not serialize access due to concurrent update". SecondStepLock::run() and the Actions' own
    // transactions run once more on it, with a fresh view.
    expect($state)->toBe('40001');
})->with(['lockUser', 'trigger']);
