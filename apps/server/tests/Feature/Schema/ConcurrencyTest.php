<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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
    $ids['doctor'] = raceValue($pdo, "INSERT INTO doctors (user_id, full_name, bmdc_number, sex, languages, status, is_bookable, is_sample)
        VALUES (?, 'Race Doctor', ?, 'female', '{bn}', 'approved', true, true) RETURNING id", [$ids['doctor_user'], "SAMPLE-RACE-{$tag}"]);
    $ids['slot'] = raceValue($pdo, "INSERT INTO slots (doctor_id, starts_at, ends_at, modes, status)
        VALUES (?, '2030-01-02 10:00+00', '2030-01-02 10:30+00', '{video}', 'open') RETURNING id", [$ids['doctor']]);
    $ids['patient_user'] = raceValue($pdo, "INSERT INTO users (account_kind, email) VALUES ('patient', ?) RETURNING id", ["race-pat-{$tag}@example.test"]);
    $ids['person'] = raceValue($pdo, "INSERT INTO persons (user_id, display_name, birth_date, sex, preferred_language, completeness_pct, created_by, is_sample)
        VALUES (?, 'Race Patient', '1990-01-01', 'male', 'bn', 50, ?, true) RETURNING id", [$ids['patient_user'], $ids['patient_user']]);
    $ids['department'] = raceValue($pdo, "INSERT INTO departments (name_en, name_bn, sort, is_active) VALUES (?, 'রেস', 1, true) RETURNING id", ["Race {$tag}"]);
    $ids['speciality'] = raceValue($pdo, "INSERT INTO specialities (department_id, slug, name_en, name_bn, is_gp, sort, is_active)
        VALUES (?, ?, 'Race', 'রেস', false, 1, true) RETURNING id", [$ids['department'], "race-{$tag}"]);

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
        doctor_id, slot_id, scheduled_start, status, fee_taka)
        VALUES (?, ?, ?, false, 'scheduled', 'video', 'first', ?, ?, ?, '2030-01-02 10:00+00', 'pending_payment', 500)";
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
    $insert = "INSERT INTO slots (doctor_id, starts_at, ends_at, modes, status) VALUES (?, ?, ?, '{video}', 'open')";

    $this->a->beginTransaction();
    raceRowCount($this->a, $insert, [$this->ids['doctor'], '2030-01-03 09:00+00', '2030-01-03 09:30+00']);

    expect(raceTry($this->b, $insert, [$this->ids['doctor'], '2030-01-03 09:15+00', '2030-01-03 09:45+00']))->toContain('lock timeout');

    $this->a->commit();

    expect(raceTry($this->b, $insert, [$this->ids['doctor'], '2030-01-03 09:15+00', '2030-01-03 09:45+00']))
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
    $holder = (string) raceValue($this->a, "INSERT INTO persons (user_id, display_name, birth_date, sex, preferred_language, completeness_pct, created_by, is_sample)
        VALUES (?, 'Race Holder', '1980-01-01', 'female', 'bn', 50, ?, true) RETURNING id", [null, $this->ids['patient_user']]);
    $child = (string) raceValue($this->a, "INSERT INTO persons (user_id, display_name, birth_date, sex, preferred_language, completeness_pct, created_by, is_sample)
        VALUES (NULL, 'Race Child', '2020-01-01', 'male', 'bn', 50, ?, true) RETURNING id", [$this->ids['patient_user']]);
    $group = (string) raceValue($this->a, "INSERT INTO family_groups (name, holder_user_id, max_members_snapshot) VALUES ('Race family', ?, 6) RETURNING id",
        [$this->ids['patient_user']]);
    $member = 'INSERT INTO family_members (family_group_id, person_id, member_role, can_manage_dependants, joined_at) VALUES (?, ?, ?, ?, now()) RETURNING id';
    $holderRow = (string) raceValue($this->a, $member, [$group, $holder, 'holder', 'true']);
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
    $this->a->exec('SET session_replication_role = DEFAULT');
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('refuses voiding a slot when a booking on it committed after the void transaction began, at REPEATABLE READ', function (): void {
    $this->a->exec('SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $this->a->beginTransaction();
    raceValue($this->a, 'SELECT status FROM slots WHERE id = ?', [$this->ids['slot']]);

    $error = raceTry($this->b, "INSERT INTO bookings (number, person_id, booked_by_user_id, acting_for, kind, mode, label, speciality_id,
        doctor_id, slot_id, scheduled_start, status, fee_taka)
        VALUES ('BK-2030-900010', ?, ?, false, 'scheduled', 'video', 'first', ?, ?, ?, '2030-01-02 10:00+00', 'confirmed', 500)",
        [$this->ids['person'], $this->ids['patient_user'], $this->ids['speciality'], $this->ids['doctor'], $this->ids['slot']]);
    expect($error)->toBeNull();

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
        ->and(raceValue($this->a, 'SELECT status FROM slots WHERE id = ?', [$this->ids['slot']]))->toBe('open');
});

it('keeps slots.booking_id naming a booking of that same slot when the slot and the booking change at once', function (string $first): void {
    $book = "INSERT INTO bookings (number, person_id, booked_by_user_id, acting_for, kind, mode, label, speciality_id,
        doctor_id, slot_id, scheduled_start, status, fee_taka)
        VALUES (?, ?, ?, false, 'scheduled', 'video', 'first', ?, ?, ?, '2030-01-02 10:00+00', 'confirmed', 500) RETURNING id";
    $booking = (string) raceValue($this->a, $book, ['BK-2030-900020', $this->ids['person'], $this->ids['patient_user'],
        $this->ids['speciality'], $this->ids['doctor'], $this->ids['slot']]);
    $other = (string) raceValue($this->a, "INSERT INTO slots (doctor_id, starts_at, ends_at, modes, status)
        VALUES (?, '2030-01-04 10:00+00', '2030-01-04 10:30+00', '{video}', 'open') RETURNING id", [$this->ids['doctor']]);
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
    raceRowCount($this->a, 'UPDATE slots SET booking_id = NULL WHERE booking_id = ?', [$booking]);
    raceRowCount($this->a, 'DELETE FROM slots WHERE id = ?', [$other]);
    $this->a->exec('SET session_replication_role = DEFAULT');
})->with(['slot names the booking first', 'booking moves first']);
