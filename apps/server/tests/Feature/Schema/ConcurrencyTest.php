<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PayoutRun;
use App\Modules\Payments\Models\WithdrawalRequest;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Support\Models\SupportTask;
use Database\Factories\Prescriptions\IngredientFactory;
use Database\Factories\Prescriptions\MedicineRuleFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PgSql\Connection;

/*
 * The double-booking guards under real concurrency (plan-WP-03 step 9, riskiest risk). Two separate connections
 * that really COMMIT, outside the test's own transaction (RefreshDatabase never commits, so a single-session test
 * would prove nothing about a race). Connection B gets a short lock_timeout: while A's transaction is open, B must
 * WAIT (shown by the timeout), and once A commits, B must be refused. Together: exactly one of the two wins.
 * Rows are committed, so the test removes them at the end (replica role skips the append-only triggers for this
 * cleanup session only).
 */

function raceConnection(string $name): PDO
{
    $default = config('database.default');
    config(["database.connections.{$name}" => config("database.connections.{$default}")]);
    DB::purge($name);
    $pdo = DB::connection($name)->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

/** @param  list<mixed>  $params */
function raceValue(PDO $pdo, string $sql, array $params = []): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
}

/** @param  list<mixed>  $params */
function raceRowCount(PDO $pdo, string $sql, array $params = []): int
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->rowCount();
}

/** Runs $sql on $pdo inside its own transaction and returns the database error text, or null when it committed. */
function raceTry(PDO $pdo, string $sql, array $params = []): ?string
{
    $pdo->beginTransaction();
    try {
        raceRowCount($pdo, $sql, $params);
        $pdo->commit();

        return null;
    } catch (PDOException $e) {
        $pdo->rollBack();

        return $e->getMessage();
    }
}

/**
 * Committed rows every race needs: a doctor with one open slot tomorrow 10:00-10:30 UTC, a patient person and a
 * speciality.
 *
 * @return array{doctor_user: string, doctor: string, slot: string, patient_user: string, person: string, department: string, speciality: string}
 */
function raceSeed(PDO $pdo): array
{
    $tag = Str::lower(Str::random(8));
    $ids = [];
    $ids['doctor_user'] = raceValue($pdo, "INSERT INTO users (account_kind, email) VALUES ('doctor', ?) RETURNING id", ["race-doc-{$tag}@example.test"]);
    // plan-WP-11 decision 24: a bookable doctor has the end date of the registration.
    $ids['doctor'] = raceValue($pdo, "INSERT INTO doctors (user_id, full_name, bmdc_number, sex, languages, status, is_bookable, credentials_valid_until, is_sample)
        VALUES (?, 'Race Doctor', ?, 'female', '{bn}', 'approved', true, '2035-12-31', true) RETURNING id", [$ids['doctor_user'], "SAMPLE-RACE-{$tag}"]);
    $ids['patient_user'] = raceValue($pdo, "INSERT INTO users (account_kind, email) VALUES ('patient', ?) RETURNING id", ["race-pat-{$tag}@example.test"]);
    $ids['person'] = raceValue($pdo, "INSERT INTO persons (user_id, display_name, birth_date, sex, preferred_language, completeness_pct, created_by, is_sample)
        VALUES (?, 'Race Patient', '1990-01-01', 'male', 'bn', 50, ?, true) RETURNING id", [$ids['patient_user'], $ids['patient_user']]);
    $ids['department'] = raceValue($pdo, "INSERT INTO departments (name_en, name_bn, sort, is_active) VALUES (?, 'রেস', 1, true) RETURNING id", ["Race {$tag}"]);
    $ids['speciality'] = raceValue($pdo, "INSERT INTO specialities (department_id, slug, name_en, name_bn, is_gp, sort, is_active)
        VALUES (?, ?, 'Race', 'রেস', false, 1, true) RETURNING id", [$ids['department'], "race-{$tag}"]);
    // plan-WP-11 decision 34: a slot names its speciality.
    $ids['slot'] = raceValue($pdo, "INSERT INTO slots (doctor_id, speciality_id, starts_at, ends_at, modes, status)
        VALUES (?, ?, '2030-01-02 10:00+00', '2030-01-02 10:30+00', '{video}', 'open') RETURNING id", [$ids['doctor'], $ids['speciality']]);

    /** @var array{doctor_user: string, doctor: string, slot: string, patient_user: string, person: string, department: string, speciality: string} */
    return array_map('strval', $ids);
}

/** @param  array{doctor_user: string, doctor: string, slot: string, patient_user: string, person: string, department: string, speciality: string}  $ids */
function raceCleanup(PDO $pdo, array $ids): void
{
    $pdo->exec('SET session_replication_role = replica');
    raceRowCount($pdo, 'DELETE FROM duty_shift_members WHERE doctor_id = ?', [$ids['doctor']]);
    raceRowCount($pdo, 'DELETE FROM duty_shifts WHERE created_by = ?', [$ids['doctor_user']]);
    raceRowCount($pdo, 'DELETE FROM bookings WHERE person_id = ?', [$ids['person']]);
    raceRowCount($pdo, 'DELETE FROM slots WHERE doctor_id = ?', [$ids['doctor']]);
    raceRowCount($pdo, 'DELETE FROM doctors WHERE id = ?', [$ids['doctor']]);
    raceRowCount($pdo, 'DELETE FROM persons WHERE id = ?', [$ids['person']]);
    raceRowCount($pdo, 'DELETE FROM specialities WHERE id = ?', [$ids['speciality']]);
    raceRowCount($pdo, 'DELETE FROM departments WHERE id = ?', [$ids['department']]);
    raceRowCount($pdo, 'DELETE FROM users WHERE id IN (?, ?)', [$ids['doctor_user'], $ids['patient_user']]);
    $pdo->exec('SET session_replication_role = DEFAULT');
}

beforeEach(function (): void {
    $this->a = raceConnection('race_a');
    $this->b = raceConnection('race_b');
    $this->b->exec("SET lock_timeout = '300ms'");
    $this->ids = raceSeed($this->a);
});

afterEach(function (): void {
    foreach (['a', 'b'] as $side) {
        if ($this->{$side}->inTransaction()) {
            $this->{$side}->rollBack();
        }
    }
    raceCleanup($this->a, $this->ids);
    DB::purge('race_a');
    DB::purge('race_b');
});

const RACE_HOLD = "UPDATE slots SET status = 'held', hold_expires_at = now() + interval '10 minutes' WHERE id = ? AND status = 'open'";

it('lets exactly one of two parallel holds take an open slot (the conditional UPDATE)', function (): void {
    $this->a->beginTransaction();
    expect(raceRowCount($this->a, RACE_HOLD, [$this->ids['slot']]))->toBe(1);

    // B waits on A's row lock: it cannot read the slot as still open and take it too.
    expect(raceTry($this->b, RACE_HOLD, [$this->ids['slot']]))->toContain('lock timeout');

    $this->a->commit();

    // After A's commit, B's same statement finds the slot held: zero rows, nothing taken.
    $this->b->beginTransaction();
    expect(raceRowCount($this->b, RACE_HOLD, [$this->ids['slot']]))->toBe(0);
    $this->b->commit();

    expect(raceValue($this->a, 'SELECT status FROM slots WHERE id = ?', [$this->ids['slot']]))->toBe('held');
});

it('keeps one live booking per slot when two bookings race (partial UNIQUE, guard 2)', function (): void {
    $insert = "INSERT INTO bookings (number, person_id, booked_by_user_id, acting_for, kind, mode, label, speciality_id,
        doctor_id, slot_id, scheduled_start, status, fee_taka, pay_by)
        VALUES (?, ?, ?, false, 'scheduled', 'video', 'first', ?, ?, ?, '2030-01-02 10:00+00', 'pending_payment', 500, '2030-01-01 00:10+00')";
    // A live booking needs a held slot since WP-12 (bookings_slot_guard).
    raceRowCount($this->a, RACE_HOLD, [$this->ids['slot']]);
    $row = fn (string $number): array => [$number, $this->ids['person'], $this->ids['patient_user'], $this->ids['speciality'],
        $this->ids['doctor'], $this->ids['slot']];

    $this->a->beginTransaction();
    raceRowCount($this->a, $insert, $row('BK-2030-900001'));

    expect(raceTry($this->b, $insert, $row('BK-2030-900002')))->toContain('lock timeout');

    $this->a->commit();

    expect(raceTry($this->b, $insert, $row('BK-2030-900002')))->toContain('bookings_one_live_per_slot_unique')
        ->and((int) raceValue($this->a, 'SELECT count(*) FROM bookings WHERE slot_id = ?', [$this->ids['slot']]))->toBe(1);
});

it('refuses a second overlapping slot for one doctor when two writers race (EXCLUDE, guard 1)', function (): void {
    $insert = "INSERT INTO slots (doctor_id, speciality_id, starts_at, ends_at, modes, status) VALUES (?, ?, ?, ?, '{video}', 'open')";
    $second = [$this->ids['doctor'], $this->ids['speciality'], '2030-01-03 09:15+00', '2030-01-03 09:45+00'];

    $this->a->beginTransaction();
    raceRowCount($this->a, $insert, [$this->ids['doctor'], $this->ids['speciality'], '2030-01-03 09:00+00', '2030-01-03 09:30+00']);

    expect(raceTry($this->b, $insert, $second))->toContain('lock timeout');

    $this->a->commit();

    expect(raceTry($this->b, $insert, $second))
        ->toContain('slots_doctor_overlap_excl');
});

it('does not let a duty shift slip past a hold that is still in flight (RT-27 guard locks the slots)', function (): void {
    $shift = (string) raceValue($this->a, "INSERT INTO duty_shifts (kind, starts_at, ends_at, rate_setting_key, status, created_by)
        VALUES ('instant_gp', '2030-01-02 09:00+00', '2030-01-02 12:00+00', 'shifts.rate.instant_gp_hour_taka', 'planned', ?) RETURNING id",
        [$this->ids['doctor_user']]);
    $member = "INSERT INTO duty_shift_members (duty_shift_id, doctor_id, role, availability) VALUES (?, ?, 'duty_doctor', 'off')";

    $this->a->beginTransaction();
    raceRowCount($this->a, RACE_HOLD, [$this->ids['slot']]);

    expect(raceTry($this->b, $member, [$shift, $this->ids['doctor']]))->toContain('lock timeout');

    $this->a->commit();

    expect(raceTry($this->b, $member, [$shift, $this->ids['doctor']]))->toContain('duty shift overlaps held or booked slot');
});

it('keeps an adult in the family when the last two adults leave at the same moment, at either isolation level', function (string $isolation): void {
    // plan-WP-08 decision 12: a holder has a login, and the group points at its holder row (a deferred FK), so the
    // group and that row are written in one committed transaction.
    $holderUser = (string) raceValue($this->a, "INSERT INTO users (account_kind, email) VALUES ('patient', ?) RETURNING id",
        ['race-holder-'.Str::lower(Str::random(8)).'@example.test']);
    $holder = (string) raceValue($this->a, "INSERT INTO persons (user_id, display_name, birth_date, sex, preferred_language, completeness_pct, created_by, is_sample)
        VALUES (?, 'Race Holder', '1980-01-01', 'female', 'bn', 50, ?, true) RETURNING id", [$holderUser, $this->ids['patient_user']]);
    $child = (string) raceValue($this->a, "INSERT INTO persons (user_id, display_name, birth_date, sex, preferred_language, completeness_pct, created_by, is_sample)
        VALUES (NULL, 'Race Child', '2020-01-01', 'male', 'bn', 50, ?, true) RETURNING id", [$this->ids['patient_user']]);
    $member = 'INSERT INTO family_members (family_group_id, person_id, member_role, can_manage_dependants, joined_at) VALUES (?, ?, ?, ?, now()) RETURNING id';
    $holderRow = (string) Str::uuid7();
    $this->a->beginTransaction();
    $group = (string) raceValue($this->a, "INSERT INTO family_groups (name, holder_user_id, holder_member_id, max_members_snapshot) VALUES ('Race family', ?, ?, 6) RETURNING id",
        [$holderUser, $holderRow]);
    raceRowCount($this->a, 'INSERT INTO family_members (id, family_group_id, person_id, member_role, can_manage_dependants, joined_at) VALUES (?, ?, ?, ?, ?, now())',
        [$holderRow, $group, $holder, 'holder', 'true']);
    $this->a->commit();
    $adultRow = (string) raceValue($this->a, $member, [$group, $this->ids['person'], 'adult', 'true']);
    raceValue($this->a, $member, [$group, $child, 'dependant', 'false']);
    $leave = 'UPDATE family_members SET left_at = now() WHERE id = ?';

    foreach ([$this->a, $this->b] as $pdo) {
        $pdo->exec("SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL {$isolation}");
    }
    // B takes its snapshot first, so at REPEATABLE READ it cannot see A's leave when it decides.
    $this->b->beginTransaction();
    raceValue($this->b, 'SELECT count(*) FROM family_members WHERE family_group_id = ?', [$group]);
    $this->a->beginTransaction();
    raceRowCount($this->a, $leave, [$holderRow]);
    $this->a->commit();

    $error = null;
    try {
        raceRowCount($this->b, $leave, [$adultRow]);
        $this->b->commit();
    } catch (PDOException $e) {
        $error = $e->getMessage();
        $this->b->rollBack();
    }

    expect($error)->not->toBeNull()
        ->and((int) raceValue($this->a, "SELECT count(*) FROM family_members WHERE family_group_id = ? AND left_at IS NULL AND member_role IN ('holder','adult')", [$group]))->toBe(1);

    foreach ([$this->a, $this->b] as $pdo) {
        $pdo->exec('SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL READ COMMITTED');
    }
    $this->a->exec('SET session_replication_role = replica');
    raceRowCount($this->a, 'DELETE FROM family_members WHERE family_group_id = ?', [$group]);
    raceRowCount($this->a, 'DELETE FROM family_groups WHERE id = ?', [$group]);
    raceRowCount($this->a, 'DELETE FROM persons WHERE id IN (?, ?)', [$holder, $child]);
    raceRowCount($this->a, 'DELETE FROM users WHERE id = ?', [$holderUser]);
    $this->a->exec('SET session_replication_role = DEFAULT');
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('refuses voiding a slot when a booking on it committed after the void transaction began, at REPEATABLE READ', function (): void {
    $this->a->exec('SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $this->a->beginTransaction();
    raceValue($this->a, 'SELECT status FROM slots WHERE id = ?', [$this->ids['slot']]);

    // The hold and the booking commit together, as WP-12 writes them (bookings_slot_guard).
    $this->b->beginTransaction();
    raceRowCount($this->b, RACE_HOLD, [$this->ids['slot']]);
    raceRowCount($this->b, "INSERT INTO bookings (number, person_id, booked_by_user_id, acting_for, kind, mode, label, speciality_id,
        doctor_id, slot_id, scheduled_start, status, fee_taka)
        VALUES ('BK-2030-900010', ?, ?, false, 'scheduled', 'video', 'first', ?, ?, ?, '2030-01-02 10:00+00', 'confirmed', 500)",
        [$this->ids['person'], $this->ids['patient_user'], $this->ids['speciality'], $this->ids['doctor'], $this->ids['slot']]);
    $this->b->commit();

    $voidError = null;
    try {
        raceRowCount($this->a, "UPDATE slots SET status = 'void' WHERE id = ?", [$this->ids['slot']]);
        $this->a->commit();
    } catch (PDOException $e) {
        $voidError = $e->getMessage();
        $this->a->rollBack();
    }
    $this->a->exec('SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL READ COMMITTED');

    expect($voidError)->not->toBeNull()
        ->and(raceValue($this->a, 'SELECT status FROM slots WHERE id = ?', [$this->ids['slot']]))->toBe('held');
});

it('keeps slots.booking_id naming a booking of that same slot when the slot and the booking change at once', function (string $first): void {
    $book = "INSERT INTO bookings (number, person_id, booked_by_user_id, acting_for, kind, mode, label, speciality_id,
        doctor_id, slot_id, scheduled_start, status, fee_taka)
        VALUES (?, ?, ?, false, 'scheduled', 'video', 'first', ?, ?, ?, '2030-01-02 10:00+00', 'confirmed', 500) RETURNING id";
    // Both slots are held: a live booking sits on no other since WP-12 (bookings_slot_guard).
    raceRowCount($this->a, RACE_HOLD, [$this->ids['slot']]);
    $booking = (string) raceValue($this->a, $book, ['BK-2030-900020', $this->ids['person'], $this->ids['patient_user'],
        $this->ids['speciality'], $this->ids['doctor'], $this->ids['slot']]);
    $other = (string) raceValue($this->a, "INSERT INTO slots (doctor_id, speciality_id, starts_at, ends_at, modes, status, hold_expires_at)
        VALUES (?, ?, '2030-01-04 10:00+00', '2030-01-04 10:30+00', '{video}', 'held', '2030-01-01 00:00+00') RETURNING id", [$this->ids['doctor'], $this->ids['speciality']]);
    $nameIt = "UPDATE slots SET status = 'booked', booking_id = ? WHERE id = ?";
    $moveIt = "UPDATE bookings SET kind = 'follow_up', slot_id = ?, scheduled_start = '2030-01-04 10:00+00' WHERE id = ?";

    [$opener, $openSql, $openArgs, $racer, $raceSql, $raceArgs] = $first === 'slot names the booking first'
        ? [$this->a, $nameIt, [$booking, $this->ids['slot']], $this->b, $moveIt, [$other, $booking]]
        : [$this->b, $moveIt, [$other, $booking], $this->a, $nameIt, [$booking, $this->ids['slot']]];
    $racer->exec("SET lock_timeout = '300ms'");
    $opener->exec("SET lock_timeout = '0'");

    $opener->beginTransaction();
    raceRowCount($opener, $openSql, $openArgs);
    $whileOpen = raceTry($racer, $raceSql, $raceArgs);
    $opener->commit();
    $afterCommit = raceTry($racer, $raceSql, $raceArgs);

    $named = DB::connection('race_a')->selectOne('SELECT s.id AS slot_id, b.slot_id AS booking_slot FROM slots s JOIN bookings b ON b.id = s.booking_id WHERE s.booking_id = ?', [$booking]);

    expect($whileOpen)->not->toBeNull()
        ->and($afterCommit)->not->toBeNull()
        ->and($named === null || $named->slot_id === $named->booking_slot)->toBeTrue();

    $this->a->exec("SET lock_timeout = '0'");
    $this->a->exec('SET session_replication_role = replica');
    raceRowCount($this->a, "UPDATE slots SET status = 'open', booking_id = NULL WHERE booking_id = ?", [$booking]);
    raceRowCount($this->a, 'DELETE FROM slots WHERE id = ?', [$other]);
    $this->a->exec('SET session_replication_role = DEFAULT');
})->with(['slot names the booking first', 'booking moves first']);

/*
 * WP-04 races (plan-WP-04 decisions 6 to 8, review items R1 to R4, R6, R8).
 *
 * The schedule is the harshest one for two writers, at both isolation levels: the SECOND writer opens its
 * transaction and takes its snapshot first; the FIRST writer then writes and holds its locks; the second sends its
 * write while the first is still open (it must wait on a lock); the first commits; the second finishes and commits.
 * The second writer runs on its own libpq connection (ext-pgsql), so its statement can really wait inside
 * PostgreSQL while the test commits the first one: at READ COMMITTED the waiting statement then goes on with the
 * first writer's rows in view, which is the case a lock-only guard gets wrong. A serialization failure at
 * REPEATABLE READ counts as the loser (plan LOW).
 *
 * Fixtures are written with the factories through race_a, so they are committed; every row the test made is removed
 * at the end by its UUIDv7 key (all keys are time ordered), with the triggers off for that cleanup session only.
 */

/** A libpq connection of its own, to the same database as race_a. */
function raceAsyncOpen(): Connection
{
    /** @var array{host: string, port: int|string, database: string, username: string, password: string|null} $config */
    $config = config('database.connections.race_a');
    $value = fn (mixed $part): string => "'".addcslashes((string) $part, "'\\")."'";
    $connection = pg_connect(sprintf('host=%s port=%s dbname=%s user=%s password=%s connect_timeout=5',
        $value($config['host']), $value($config['port']), $value($config['database']), $value($config['username']),
        $value($config['password'] ?? '')), PGSQL_CONNECT_FORCE_NEW);
    if ($connection === false) {
        throw new RuntimeException('raceAsyncOpen: no connection');
    }

    return $connection;
}

/** Waits for every result of the statements sent on $connection; returns the first error text, or null. */
function raceAsyncCollect(Connection $connection): ?string
{
    $error = null;
    while (($result = pg_get_result($connection)) !== false) {
        if ($error === null && pg_result_status($result) === PGSQL_FATAL_ERROR) {
            $error = pg_result_error($result);
        }
    }

    return $error;
}

function raceAsyncRun(Connection $connection, string $sql): ?string
{
    pg_send_query($connection, $sql);

    return raceAsyncCollect($connection);
}

/**
 * Runs the WP-04 race schedule (see above). $firstSql and $secondSql may each hold several statements.
 *
 * @return array{first: ?string, second: ?string, waited: bool} each side's error text (null = committed), and whether
 *                                                              the second was still waiting when the first committed
 */
function raceTwoWriters(PDO $first, string $firstSql, string $secondSql, string $isolation): array
{
    $second = raceAsyncOpen();
    $first->exec("SET lock_timeout = '5s'");
    try {
        raceAsyncRun($second, "SET lock_timeout = '5s'");
        raceAsyncRun($second, "BEGIN ISOLATION LEVEL {$isolation}");
        raceAsyncRun($second, 'SELECT 1'); // the second writer's snapshot is taken here, before the first writes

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
        usleep(150_000); // ample: the second writer reaches its lock within milliseconds
        $waited = pg_connection_busy($second);

        if ($firstError === null) {
            try {
                $first->commit();
            } catch (PDOException $e) {
                $firstError = $e->getMessage();
            }
        }

        $secondError = raceAsyncCollect($second);
        if ($secondError === null) {
            $secondError = raceAsyncRun($second, 'COMMIT');
        } else {
            raceAsyncRun($second, 'ROLLBACK');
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
 * Runs $make in one committed transaction on race_a, with race_a as the default connection, so the factories write
 * rows that the two racing connections can see.
 *
 * @template T
 *
 * @param  Closure(): T  $make
 * @return T
 */
function raceCommitted(Closure $make): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('race_a');
    try {
        return DB::connection('race_a')->transaction($make);
    } finally {
        DB::setDefaultConnection($default);
    }
}

/** Removes every row committed since $marker (a UUIDv7): rows keyed by a time-ordered uuid, plus the doctors (random ids) and the two keyless tables the factories touch. */
function raceCleanupSince(PDO $pdo, string $marker): void
{
    $pdo->exec("SET lock_timeout = '0'");
    $pdo->exec('SET session_replication_role = replica');
    $tables = $pdo->query("SELECT c.relname FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.atttypid = 'uuid'::regtype
        WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition")->fetchAll(PDO::FETCH_COLUMN);
    // A doctor's id is random (plan-WP-10 T9), so it says nothing about when the row was made: its login does.
    raceRowCount($pdo, 'DELETE FROM doctor_specialities WHERE doctor_id IN (SELECT id FROM doctors WHERE user_id >= ?::uuid)', [$marker]);
    raceRowCount($pdo, 'DELETE FROM doctors WHERE user_id >= ?::uuid', [$marker]);
    foreach (array_diff($tables, ['doctors']) as $table) {
        raceRowCount($pdo, "DELETE FROM \"{$table}\" WHERE id >= ?::uuid", [$marker]);
    }
    raceRowCount($pdo, 'DELETE FROM ledger_balances WHERE account_id >= ?::uuid', [$marker]);
    $pdo->exec('SET session_replication_role = DEFAULT');
}

/** A cash refund on one payment of a checkout, as the refund Action would insert it (reason 'admin': may repeat). */
function raceRefundSql(PDO $pdo, string $checkout, string $payment, int $cash): string
{
    return sprintf("INSERT INTO refunds (checkout_id, payment_id, amount_taka, cash_taka, wallet_taka, fraction_bp,
        coupon_released_taka, token_released_taka, doctor_clawback_taka, platform_part_taka, destination, reason_code,
        rule_snapshot, status, from_payment_taka, base_taka, to_send_taka, second_person_needed) VALUES (%s, %s, %d, %d, 0, 2000, 0, 0, 0, 0, 'original_method', 'admin', '{}', 'requested', %d, %d, 0, false)",
        $pdo->quote($checkout), $pdo->quote($payment), $cash, $cash, $cash, $cash);
}

/**
 * A paid checkout of $total taka, paid by the given gateway payments (committed in one transaction, so the settle
 * check at commit sees them).
 *
 * @param  list<int>  $payments
 * @return array{0: string, 1: list<string>} checkout id, payment ids
 */
function racePaidCheckout(int $total, array $payments): array
{
    return raceCommitted(function () use ($total, $payments): array {
        $checkout = (string) Checkout::factory()->paid()->create(['subtotal_taka' => $total, 'total_taka' => $total])->getKey();
        $ids = array_map(fn (int $amount): string => (string) Payment::factory()->paid()
            ->create(['checkout_id' => $checkout, 'amount_taka' => $amount])->getKey(), $payments);

        return [$checkout, $ids];
    });
}

/** @return list<string> the isolation levels every WP-04 race runs at */
function raceLevels(): array
{
    return ['READ COMMITTED', 'REPEATABLE READ'];
}

/**
 * A draft version of a prescription and what signing it needs: the doctor and a session of that doctor.
 *
 * @return array{version: string, prescription: string, doctor: string, session: string, rule_set: string, content: string}
 */
function raceDraftVersion(): array
{
    return raceCommitted(function (): array {
        $version = PrescriptionVersion::factory()->create();
        $doctor = (string) Prescription::query()->whereKey($version->getAttribute('prescription_id'))->value('doctor_id');
        $session = DeviceSession::factory()->create(['user_id' => Doctor::query()->whereKey($doctor)->value('user_id'), 'app' => 'doctor_app']);

        return ['version' => (string) $version->getKey(), 'prescription' => (string) $version->getAttribute('prescription_id'), 'doctor' => $doctor, 'session' => (string) $session->getKey(),
            'rule_set' => (string) $version->getAttribute('rule_set_id'), 'content' => IngredientFactory::named('paracetamol')[0]];
    });
}

/**
 * What the database wants of a signature (plan-WP-17): the facts, both parts of the words, the second hash and the seal; the label follows.
 *
 * @param  array{version: string, prescription: string, doctor: string, session: string, rule_set: string, content: string}  $draft
 */
function raceSignSql(PDO $pdo, array $draft): string
{
    return sprintf("UPDATE prescription_versions SET status = 'signed', signed_at = now(), signed_by_doctor_id = %2\$s,
        signed_device_session_id = %3\$s, signature_method = 'session', content_hash = decode(repeat('ab', 32), 'hex'),
        mode_at_sign = 'video', video_seconds_at_sign = 600, safety_facts_enc = 'x', patient_words_enc = 'x', record_words_enc = 'x',
        record_hash = decode(repeat('cd', 32), 'hex'), seal = decode(repeat('ef', 64), 'hex'), seal_key_id = 'test' WHERE id = %1\$s;
        UPDATE prescriptions SET current_version_id = %1\$s, status = 'signed' WHERE id = %4\$s",
        $pdo->quote($draft['version']), $pdo->quote($draft['doctor']), $pdo->quote($draft['session']), $pdo->quote($draft['prescription']));
}

describe('WP-04', function (): void {
    beforeEach(function (): void {
        // Two milliseconds back: a PHP-made UUIDv7 of this same millisecond may sort below a database-made one.
        $this->marker = (string) raceValue($this->a, "SELECT uuidv7(interval '-2 milliseconds')::text");
    });

    afterEach(function (): void {
        if ($this->a->inTransaction()) {
            $this->a->rollBack();
        }
        raceCleanupSince($this->a, $this->marker);
    });

    it('keeps the live refunds of a checkout within the money paid when two refunds race (R1)', function (string $isolation): void {
        [$checkout, [$payment]] = racePaidCheckout(500, [500]);

        $race = raceTwoWriters($this->a, raceRefundSql($this->a, $checkout, $payment, 300),
            raceRefundSql($this->a, $checkout, $payment, 300), $isolation);

        expect($race['first'])->toBeNull()
            ->and($race['second'])->not->toBeNull()
            ->and((int) raceValue($this->a, "SELECT count(*) FROM refunds WHERE checkout_id = ? AND status IN ('requested','approved','initiated','succeeded')", [$checkout]))->toBe(1)
            ->and((bool) raceValue($this->a, "SELECT (SELECT coalesce(sum(amount_taka), 0) FROM refunds WHERE checkout_id = c.id
                AND status IN ('requested','approved','initiated','succeeded')) <= c.money_paid_taka FROM checkouts c WHERE c.id = ?", [$checkout]))->toBeTrue()
            ->and($race['waited'])->toBeTrue();
    })->with(raceLevels());

    it('never ends with live refunds above the money paid when a refund races money_paid going down (R1)', function (string $first, string $isolation): void {
        [$checkout, $payment] = raceCommitted(function (): array {
            $checkout = (string) Checkout::factory()->create(['status' => 'awaiting_payment', 'money_paid_taka' => 500])->getKey();

            return [$checkout, (string) Payment::factory()->paid()->create(['checkout_id' => $checkout, 'amount_taka' => 500])->getKey()];
        });
        $refund = raceRefundSql($this->a, $checkout, $payment, 400);
        $lower = sprintf('UPDATE checkouts SET money_paid_taka = 100 WHERE id = %s', $this->a->quote($checkout));

        $race = $first === 'refund first'
            ? raceTwoWriters($this->a, $refund, $lower, $isolation)
            : raceTwoWriters($this->a, $lower, $refund, $isolation);

        expect($race['first'])->toBeNull()
            ->and($race['second'])->not->toBeNull()
            ->and((bool) raceValue($this->a, "SELECT (SELECT coalesce(sum(amount_taka), 0) FROM refunds WHERE checkout_id = c.id
                AND status IN ('requested','approved','initiated','succeeded')) <= c.money_paid_taka FROM checkouts c WHERE c.id = ?", [$checkout]))->toBeTrue()
            ->and($race['waited'])->toBeTrue();
    })->with(['refund first', 'money paid lowered first'])->with(raceLevels());

    it('keeps the live cash refunds of one payment within its amount when two refunds race (R1)', function (string $isolation): void {
        // 1000 taka paid as 500 + 500: two 300 taka refunds fit the checkout but not the first payment.
        [$checkout, [$payment]] = racePaidCheckout(1000, [500, 500]);

        $race = raceTwoWriters($this->a, raceRefundSql($this->a, $checkout, $payment, 300),
            raceRefundSql($this->a, $checkout, $payment, 300), $isolation);

        expect($race['first'])->toBeNull()
            ->and($race['second'])->not->toBeNull()
            ->and((int) raceValue($this->a, "SELECT coalesce(sum(cash_taka), 0) FROM refunds WHERE payment_id = ?
                AND status IN ('requested','approved','initiated','succeeded')", [$payment]))->toBeLessThanOrEqual(500)
            ->and($race['waited'])->toBeTrue();
    })->with(raceLevels());

    it('keeps one open withdrawal request per doctor when two requests race', function (string $isolation): void {
        $doctor = raceCommitted(fn (): string => (string) Doctor::factory()->create()->getKey());
        $request = sprintf("INSERT INTO withdrawal_requests (doctor_id, amount_taka, available_at_request_taka, minimum_taka_snapshot, status)
            VALUES (%s, 3000, 5000, 1000, 'requested')", $this->a->quote($doctor));

        $race = raceTwoWriters($this->a, $request, $request, $isolation);

        expect($race['first'])->toBeNull()
            ->and($race['second'])->not->toBeNull()
            ->and((int) raceValue($this->a, "SELECT count(*) FROM withdrawal_requests WHERE doctor_id = ? AND status IN ('requested','approved','in_payout')", [$doctor]))->toBe(1)
            ->and($race['waited'])->toBeTrue();
    })->with(raceLevels());

    it('never leaves a pending payout item on a rejected request when the item races the reject (R2)', function (string $first, string $isolation): void {
        [$request, $doctor, $run] = raceCommitted(function (): array {
            $request = WithdrawalRequest::factory()->approved()->create();

            return [(string) $request->getKey(), (string) $request->getAttribute('doctor_id'), (string) PayoutRun::factory()->create()->getKey()];
        });
        $item = sprintf("INSERT INTO payout_items (payout_run_id, withdrawal_request_id, doctor_id, amount_taka, method, status)
            VALUES (%1\$s, %2\$s, %3\$s, 3000, 'bank', 'pending');
            UPDATE payout_runs SET total_taka = total_taka + 3000 WHERE id = %1\$s", $this->a->quote($run), $this->a->quote($request), $this->a->quote($doctor));
        $reject = sprintf("UPDATE withdrawal_requests SET status = 'rejected', decided_at = now(), reject_reason = 'Race reject' WHERE id = %s",
            $this->a->quote($request));

        $race = $first === 'item first'
            ? raceTwoWriters($this->a, $item, $reject, $isolation)
            : raceTwoWriters($this->a, $reject, $item, $isolation);

        expect($race['first'])->toBeNull()
            ->and($race['second'])->not->toBeNull()
            ->and((int) raceValue($this->a, "SELECT count(*) FROM payout_items i JOIN withdrawal_requests w ON w.id = i.withdrawal_request_id
                WHERE w.id = ? AND w.status IN ('rejected','cancelled') AND i.status IN ('pending','paid')", [$request]))->toBe(0)
            ->and($race['waited'])->toBeTrue();
    })->with(['item first', 'reject first'])->with(raceLevels());

    it('keeps a draft run total equal to its items when two items are added at once (R2, no lost update)', function (string $writer, string $isolation): void {
        [$run, $one, $two] = raceCommitted(function (): array {
            $one = WithdrawalRequest::factory()->approved()->create(['amount_taka' => 3000]);
            $two = WithdrawalRequest::factory()->approved()->create(['amount_taka' => 2000]);

            return [(string) PayoutRun::factory()->create()->getKey(), $one, $two];
        });
        $item = fn (WithdrawalRequest $request, string $total): string => sprintf("INSERT INTO payout_items
            (payout_run_id, withdrawal_request_id, doctor_id, amount_taka, method, status) VALUES (%1\$s, %2\$s, %3\$s, %4\$d, 'bank', 'pending');
            UPDATE payout_runs SET total_taka = %5\$s WHERE id = %1\$s", $this->a->quote($run), $this->a->quote((string) $request->getKey()),
            $this->a->quote((string) $request->getAttribute('doctor_id')), (int) $request->getAttribute('amount_taka'), $total);

        // 'stale total': the second writer computed the run total from its own snapshot (0 + 2000) and writes it as is.
        $race = raceTwoWriters($this->a, $item($one, 'total_taka + 3000'),
            $item($two, $writer === 'increment' ? 'total_taka + 2000' : '2000'), $isolation);

        $state = DB::connection('race_a')->selectOne('SELECT r.total_taka, (SELECT coalesce(sum(amount_taka), 0) FROM payout_items WHERE payout_run_id = r.id) AS items
            FROM payout_runs r WHERE r.id = ?', [$run]);

        expect($race['first'])->toBeNull()
            ->and((int) $state->total_taka)->toBe((int) $state->items)
            ->and($race['waited'])->toBeTrue();
        if ($writer === 'increment' && $isolation === 'READ COMMITTED') {
            // No false refusal: the increment waits, then adds to the committed total.
            expect($race['second'])->toBeNull()->and((int) $state->total_taka)->toBe(5000);
        } else {
            expect($race['second'])->not->toBeNull();
        }
    })->with(['increment', 'stale total'])->with(raceLevels());

    it('never settles a checkout whose paid dues differ from dues_added_taka when a due is paid into it at the same time (R6)', function (string $first, string $isolation): void {
        [$checkout, $due] = raceCommitted(function (): array {
            $person = (string) Person::factory()->create()->getKey();
            // 'package', not 'booking': the open-due rule of a booking checkout would refuse the settle on its own.
            $checkout = (string) Checkout::factory()->create(['person_id' => $person, 'purpose_type' => 'package', 'subtotal_taka' => 500,
                'dues_added_taka' => 100, 'total_taka' => 600, 'status' => 'awaiting_payment'])->getKey();
            Payment::factory()->paid()->create(['checkout_id' => $checkout, 'amount_taka' => 600]);
            $paid = PatientDue::factory()->create(['person_id' => $person, 'amount_taka' => 100]);
            PatientDue::query()->whereKey($paid->getKey())->update(['status' => 'paid', 'paid_checkout_id' => $checkout]);

            return [$checkout, (string) PatientDue::factory()->create(['person_id' => $person, 'amount_taka' => 100])->getKey()];
        });
        $settle = sprintf("UPDATE checkouts SET status = 'paid', money_paid_taka = 600 WHERE id = %s", $this->a->quote($checkout));
        $payDue = sprintf("UPDATE patient_dues SET status = 'paid', paid_checkout_id = %s WHERE id = %s", $this->a->quote($checkout), $this->a->quote($due));

        $race = $first === 'settle first'
            ? raceTwoWriters($this->a, $settle, $payDue, $isolation)
            : raceTwoWriters($this->a, $payDue, $settle, $isolation);

        $state = DB::connection('race_a')->selectOne("SELECT c.status, c.dues_added_taka,
            (SELECT coalesce(sum(amount_taka), 0) FROM patient_dues WHERE paid_checkout_id = c.id AND status = 'paid') AS dues_paid
            FROM checkouts c WHERE c.id = ?", [$checkout]);

        expect($race['first'])->toBeNull()
            ->and($race['second'])->not->toBeNull()
            ->and($state->status !== 'paid' || (int) $state->dues_paid === (int) $state->dues_added_taka)->toBeTrue()
            ->and($race['waited'])->toBeTrue();
    })->with(['settle first', 'due paid first'])->with(raceLevels());

    it('never commits a rule entry inside a set that left draft when the entry races the move to review (R8)', function (string $table, string $first, string $isolation): void {
        $kind = $table === 'medicine_rules' ? 'medicine_rules' : 'danger_signs';
        $set = raceCommitted(fn (): string => MedicineRuleFactory::draftRuleSetId($kind));
        $entry = $table === 'medicine_rules'
            ? sprintf("INSERT INTO medicine_rules (rule_set_id, match_type, generic_name, list_tag, applies_when, on_violation)
                VALUES (%s, 'generic', 'race-generic', 'O', '{}', 'allow')", $this->a->quote($set))
            : sprintf("INSERT INTO danger_signs (rule_set_id, code, label_bn, label_en, applies_to, action, sort)
                VALUES (%s, 'race_sign', 'race', 'Race', 'all', 'emergency_first', 1)", $this->a->quote($set));
        $move = sprintf("UPDATE rule_sets SET status = 'in_review' WHERE id = %s", $this->a->quote($set));

        $race = $first === 'move first'
            ? raceTwoWriters($this->a, $move, $entry, $isolation)
            : raceTwoWriters($this->a, $entry, $move, $isolation);
        $entries = (int) raceValue($this->a, "SELECT count(*) FROM {$table} WHERE rule_set_id = ?", [$set]);

        expect($race['first'])->toBeNull()->and($race['waited'])->toBeTrue();
        if ($first === 'move first') {
            // The entry came after the move: refused, the set in review holds nothing new.
            expect($race['second'])->not->toBeNull()->and($entries)->toBe(0);
        } else {
            // The entry committed while the set was a draft. At READ COMMITTED the move waits and goes on with the entry
            // in view; at REPEATABLE READ its snapshot predates the entry (a publish validating the entries would miss
            // it), so the move must lose (R8: the no-op UPDATE, not a FOR SHARE lock).
            expect($entries)->toBe(1)
                ->and($race['second'] === null)->toBe($isolation === 'READ COMMITTED')
                ->and(raceValue($this->a, 'SELECT status FROM rule_sets WHERE id = ?', [$set]))->toBe($race['second'] === null ? 'in_review' : 'draft');
        }
    })->with(['medicine_rules', 'danger_signs'])->with(['move first', 'entry first'])->with(raceLevels());

    it('never adds a medicine to a version after it was signed when the item races the signature (R3)', function (string $first, string $isolation): void {
        $draft = raceDraftVersion();
        $sign = raceSignSql($this->a, $draft);
        // With its content: a line without one can never be signed.
        $item = sprintf("WITH line AS (INSERT INTO prescription_items (version_id, name_snapshot, generic_snapshot, strength, dose, schedule_kind, dose_unit,
            route, duration_days, timing_kind, dose_morning, dose_noon, dose_night, list_tag_snapshot, sort)
            VALUES (%s, 'RACE TABLET', 'paracetamol', '500 mg', '1+0+1', 'marks', 'tablet', 'oral', 5, 'after_food', 1, 0, 1, 'O', 1) RETURNING id, version_id)
            INSERT INTO prescription_item_ingredients (item_id, version_id, ingredient_id) SELECT id, version_id, %s FROM line",
            $this->a->quote($draft['version']), $this->a->quote($draft['content']));

        $race = $first === 'sign first'
            ? raceTwoWriters($this->a, $sign, $item, $isolation)
            : raceTwoWriters($this->a, $item, $sign, $isolation);
        $items = (int) raceValue($this->a, 'SELECT count(*) FROM prescription_items WHERE version_id = ?', [$draft['version']]);
        $status = raceValue($this->a, 'SELECT status FROM prescription_versions WHERE id = ?', [$draft['version']]);

        expect($race['first'])->toBeNull()->and($race['waited'])->toBeTrue();
        if ($first === 'sign first') {
            expect($race['second'])->not->toBeNull()->and($status)->toBe('signed')->and($items)->toBe(0);
        } else {
            // The item was there before the signature. At READ COMMITTED the signature waits and goes on with it; at
            // REPEATABLE READ the signer's snapshot predates the item (its content hash would not cover it), so the
            // signature must lose.
            expect($items)->toBe(1)
                ->and($race['second'] === null)->toBe($isolation === 'READ COMMITTED')
                ->and($status)->toBe($race['second'] === null ? 'signed' : 'draft');
        }
    })->with(['sign first', 'item first'])->with(raceLevels());

    it('never signs a version on a medicine rule set retired before the signature committed (R3)', function (string $first, string $isolation): void {
        $draft = raceDraftVersion();
        $sign = raceSignSql($this->a, $draft);
        $retire = sprintf("UPDATE rule_sets SET status = 'retired' WHERE id = %s", $this->a->quote($draft['rule_set']));

        $race = $first === 'retire first'
            ? raceTwoWriters($this->a, $retire, $sign, $isolation)
            : raceTwoWriters($this->a, $sign, $retire, $isolation);
        $status = raceValue($this->a, 'SELECT status FROM prescription_versions WHERE id = ?', [$draft['version']]);

        expect($race['first'])->toBeNull()->and($race['waited'])->toBeTrue();
        if ($first === 'retire first') {
            expect($race['second'])->not->toBeNull()->and($status)->toBe('draft');
        } else {
            // Signed while the set was active; the retire then waits for the signature and goes on.
            expect($race['second'])->toBeNull()->and($status)->toBe('signed');
        }
    })->with(['retire first', 'sign first'])->with(raceLevels());

    it('never changes the doctor of a consult that already started when the booking pass races the start (R4)', function (string $first, string $isolation): void {
        $ids = raceCommitted(function (): array {
            $from = (string) Doctor::factory()->create()->getKey();
            $to = (string) Doctor::factory()->create()->getKey();
            $booking = Booking::factory()->instant()->create(['doctor_id' => $from, 'status' => 'assigned']);
            $consent = ConsentRecord::factory()->create(['person_id' => $booking->getAttribute('person_id')]);
            $consult = Consult::factory()->waiting()->create(['booking_id' => $booking->getKey(), 'consent_record_id' => $consent->getKey()]);

            return ['from' => $from, 'to' => $to, 'booking' => (string) $booking->getKey(), 'consult' => (string) $consult->getKey()];
        });
        $pass = sprintf('UPDATE bookings SET doctor_id = %s WHERE id = %s', $this->a->quote($ids['to']), $this->a->quote($ids['booking']));
        $start = sprintf("UPDATE consults SET status = 'in_progress', started_at = now() WHERE id = %s", $this->a->quote($ids['consult']));

        $race = $first === 'start first'
            ? raceTwoWriters($this->a, $start, $pass, $isolation)
            : raceTwoWriters($this->a, $pass, $start, $isolation);
        $consult = DB::connection('race_a')->selectOne('SELECT c.status, c.doctor_id, b.doctor_id AS booking_doctor
            FROM consults c JOIN bookings b ON b.id = c.booking_id WHERE c.id = ?', [$ids['consult']]);

        expect($race['first'])->toBeNull()
            ->and($consult->doctor_id)->toBe($consult->booking_doctor)
            ->and($race['waited'])->toBeTrue();
        if ($first === 'start first') {
            // The call started with the first doctor: the pass is refused as a whole, booking included.
            expect($race['second'])->not->toBeNull()
                ->and($consult->status)->toBe('in_progress')
                ->and($consult->doctor_id)->toBe($ids['from']);
        } else {
            // The pass committed while the start waited: the start goes on with the new doctor (READ COMMITTED), or loses
            // at REPEATABLE READ, where it decided on the old doctor.
            expect($consult->doctor_id)->toBe($ids['to'])
                ->and($race['second'] === null)->toBe($isolation === 'READ COMMITTED')
                ->and($consult->status)->toBe($race['second'] === null ? 'in_progress' : 'waiting');
        }
    })->with(['start first', 'pass first'])->with(raceLevels());
});

/*
 * WP-05 races (plan-WP-05 file list). Each group proved its own races next to its schema tests, on two committing
 * connections at both isolation levels: coupons, token spends and expiry, and the refund token caps in
 * PerksConcurrencyTest; entitlement usages and plan members in ServicesSchemaTest; a video publish against its
 * rendition leaving ready in EducationSchemaTest; a booking pass against an intervention in DoctorPortalSchemaTest.
 * The one race of the plan's list with no home yet is here.
 */
describe('WP-05', function (): void {
    beforeEach(function (): void {
        $this->marker = (string) raceValue($this->a, "SELECT uuidv7(interval '-2 milliseconds')::text");
    });

    afterEach(function (): void {
        if ($this->a->inTransaction()) {
            $this->a->rollBack();
        }
        raceCleanupSince($this->a, $this->marker);
    });

    it('keeps one pending patient decision per booking when two dearer passes race (decision 11)', function (string $isolation): void {
        $ids = raceCommitted(function (): array {
            $booking = Booking::factory()->create();
            $task = fn (): string => (string) SupportTask::factory()->create(['booking_id' => $booking->id, 'person_id' => $booking->person_id])->getKey();

            return ['booking' => (string) $booking->id, 'doctor' => (string) $booking->doctor_id,
                'tasks' => [$task(), $task()], 'doctors' => [(string) Doctor::factory()->create()->id, (string) Doctor::factory()->create()->id]];
        });
        $pass = fn (int $i): string => sprintf("INSERT INTO booking_interventions (booking_id, doctor_id, action, reason, new_doctor_id,
            old_fee_taka, new_fee_taka, fee_difference_taka, patient_decision, decision_due_at, support_task_id, acted_by_user_id, once_key, old_start, new_start)
            SELECT %s, d.id, 'pass', 'Doctor is unwell today', %s, 500, 700, 200, 'pending', now() + interval '30 minutes', %s, d.user_id, uuidv7()::text,
                   '2031-01-01 09:00+00', '2031-01-01 09:00+00' FROM doctors d WHERE d.id = %s",
            $this->a->quote($ids['booking']), $this->a->quote($ids['doctors'][$i]), $this->a->quote($ids['tasks'][$i]), $this->a->quote($ids['doctor']));

        $race = raceTwoWriters($this->a, $pass(0), $pass(1), $isolation);

        expect($race['first'])->toBeNull()
            ->and($race['second'])->toMatch('/booking_interventions_one_pending_unique|could not serialize/')
            ->and($race['waited'])->toBeTrue()
            ->and((int) raceValue($this->a, "SELECT count(*) FROM booking_interventions WHERE booking_id = ? AND patient_decision = 'pending'", [$ids['booking']]))->toBe(1);
    })->with(raceLevels());
});
