<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Time\TestClock;
use App\Modules\Doctors\Actions\Review\RecomputeBookability;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Jobs\ReconcileDoctorSlotsJob;
use App\Modules\Doctors\Support\CalendarLock;
use App\Modules\Doctors\Support\ShiftLock;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CalendarFixtures;
use Tests\Support\RaceDoctors;
use Tests\Support\ReconcileSlotsNaive;

/*
 * The races of the calendar core (plan-WP-11, Proof, numbers 4 to 9, 13, 20 and 36): two connections that commit, at READ
 * COMMITTED and at REPEATABLE READ.
 *
 * The order is fixed without a clock. FIRST does its writes on the parent's race connection and leaves them uncommitted;
 * SECOND starts in a forked child on a connection of its own; the parent asks the database until it sees that the child waits
 * for a lock; only then FIRST commits. What must hold afterwards:
 * - READ COMMITTED (the application's level): the end state named in the test;
 * - REPEATABLE READ: SECOND fails with a serialization error and leaves nothing behind; run once more, by itself, it reaches
 *   the same end state.
 *
 * To see that a race can fail, run it against a wrong shape:
 *   WP11_RECONCILE=mark_then_withdraw|withdraw_then_mark|stale_cte|skip_locked   (races 5, 7, 13, 20; ReconcileSlotsNaive)
 *   WP11_SHIFT_LOCK=without                                            (race 36: no second read of the members, no touch)
 *
 * What stands in for later work, and is the contract for it: CalendarFixtures::hold(), release(), book(), cancel() for WP-12;
 * wp11cSavePlan(), wp11cPublish(), wp11cMoveShift(), wp11cSwap() below for groups D, E1 and E2.
 */

const WP11C_LEVELS = ['READ COMMITTED', 'REPEATABLE READ'];
const WP11C_SLOT = '2027-01-17 10:00';

/** The answer of a race's second side that never waited and never failed. */
const WP11C_SERIALIZATION = '40001';

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');

    $this->marker = (string) Str::uuid7();
    usleep(2_000);
    $default = config('database.default');
    foreach (['wp11c_first', 'wp11c_second'] as $name) {
        config(["database.connections.{$name}" => config("database.connections.{$default}")]);
        DB::purge($name);
    }

    // The children read the settings on their own connections, so the definitions are committed too, unless they are there.
    $this->definitions = wp11cCommitted(function (): bool {
        $missing = DB::table('setting_definitions')->doesntExist();
        if ($missing) {
            (new SettingDefinitionSeeder)->run();
        }

        return $missing;
    });
    [$this->doctor, $this->slot] = wp11cCommitted(function (): array {
        $doctorId = CalendarFixtures::doctor();
        CalendarFixtures::block($doctorId, 7, '09:00', '11:00');
        app(ReconcileSlots::class)->handle($doctorId);

        return [$doctorId, CalendarFixtures::slotAt($doctorId, WP11C_SLOT)];
    });
});

afterEach(function (): void {
    DB::connection('wp11c_first')->rollBack(0);
    $pdo = DB::connection('wp11c_first')->getPdo();
    $pdo->exec('SET session_replication_role = replica');
    $tables = $pdo->query("SELECT c.relname FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.atttypid = 'uuid'::regtype
        WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition")->fetchAll(PDO::FETCH_COLUMN);
    RaceDoctors::delete($pdo, $this->marker);
    foreach ($tables as $table) {
        $pdo->prepare("DELETE FROM \"{$table}\" WHERE id >= ?::uuid")->execute([$this->marker]);
    }
    foreach (['doctor_specialities', 'doctor_calendars'] as $table) {
        $pdo->prepare("DELETE FROM {$table} WHERE doctor_id >= ?::uuid")->execute([$this->marker]);
    }
    if ($this->definitions) {
        $pdo->exec('DELETE FROM setting_definitions');
    }
    DB::purge('wp11c_first');
    DB::purge('wp11c_second');
});

/** Runs $work with the parent's race connection as the default one, so fixtures and Actions write there. */
function wp11cOnFirst(Closure $work): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('wp11c_first');
    try {
        return $work();
    } finally {
        DB::setDefaultConnection($default);
    }
}

function wp11cCommitted(Closure $work): mixed
{
    return wp11cOnFirst(fn (): mixed => DB::transaction($work));
}

/**
 * Runs the race: $first writes and stays uncommitted, $second runs in a child until it waits, $first commits.
 *
 * @return array{waited: bool, value: mixed, error: string|null} what $second did: its value, or a SQLSTATE or an error name
 */
function wp11cRace(string $level, Closure $first, Closure $second): array
{
    $one = DB::connection('wp11c_first');
    $one->beginTransaction();
    $one->statement("SET TRANSACTION ISOLATION LEVEL {$level}");
    wp11cOnFirst($first);

    [$socket, $pid] = wp11cChild($level, $second);
    $backend = (int) trim((string) fgets($socket));
    // Its own look at the server, outside the open transaction: whether the child waits for a lock, or is done.
    $waited = false;
    $deadline = hrtime(true) + 15_000_000_000;
    stream_set_blocking($socket, false);
    $answer = '';
    while (hrtime(true) < $deadline) {
        $answer .= (string) stream_get_contents($socket);
        if ($answer !== '' || feof($socket)) {
            break;
        }
        if ($waited = DB::connection('wp11c_second')->scalar('SELECT cardinality(pg_blocking_pids(?)) > 0', [$backend])) {
            break;
        }
        usleep(2_000);
    }

    $one->commit();
    stream_set_blocking($socket, true);
    $answer .= (string) stream_get_contents($socket);
    fclose($socket);
    pcntl_waitpid($pid, $status);

    return ['waited' => $waited, ...json_decode($answer, true, flags: JSON_THROW_ON_ERROR)];
}

/** @return array{0: resource, 1: int} the child's socket and process id */
function wp11cChild(string $level, Closure $work): array
{
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP) ?: throw new RuntimeException('no socket pair');
    $pid = pcntl_fork();
    if ($pid !== 0) {
        fclose($pair[1]);

        return [$pair[0], $pid];
    }

    // The child never touches the inherited connections and ends with SIGKILL, so none of them is closed under the parent.
    fclose($pair[0]);
    $inherited = array_map(fn ($connection): array => [$connection->getRawPdo(), $connection->getRawReadPdo()], DB::getConnections());
    $result = ['value' => null, 'error' => 'the child gave no answer'];
    try {
        config(['database.connections.wp11c_child' => [...config('database.connections.wp11c_first'), 'isolation_level' => strtolower($level)]]);
        DB::setDefaultConnection('wp11c_child');
        DB::statement("SET lock_timeout = '10s'");
        fwrite($pair[1], DB::scalar('SELECT pg_backend_pid()')."\n");
        $result = ['value' => DB::transaction($work), 'error' => null];
    } catch (StaleWrite) {
        $result = ['value' => null, 'error' => StaleWrite::CODE];
    } catch (Throwable $e) {
        // A serialization failure inside a transaction arrives as another class with the driver's error behind it.
        for ($cause = $e; $cause !== null && (! $cause instanceof PDOException || $cause instanceof DeadlockException); $cause = $cause->getPrevious()) {
        }
        $result = ['value' => null, 'error' => $cause instanceof PDOException ? (string) $cause->getCode() : $e::class.': '.$e->getMessage()];
    } finally {
        fwrite($pair[1], json_encode($result, JSON_THROW_ON_ERROR));
        fflush($pair[1]);
        posix_kill(posix_getpid(), SIGKILL);
    }
    exit(1); // not reached
}

/**
 * The race, and at REPEATABLE READ the rule that the loser fails with a serialization error, writes nothing and then does its
 * work by itself. Gives what $second ended with.
 *
 * @param  Closure(): mixed  $written  what $second would leave behind, read after the failure
 */
function wp11cRaceThenAgain(string $level, Closure $first, Closure $second, Closure $written): array
{
    $before = null;
    $answer = wp11cRace($level, function () use ($first, $written, &$before): void {
        $before = $written();
        $first();
    }, $second);

    if ($level === 'REPEATABLE READ' && $answer['error'] === WP11C_SERIALIZATION) {
        expect(wp11cOnFirst($written))->toBe($before, 'the loser left something behind');
        try {
            $answer = [...$answer, 'value' => wp11cCommitted($second), 'error' => null];
        } catch (StaleWrite) {
            $answer['error'] = StaleWrite::CODE;
        } catch (QueryException $e) {
            $answer['error'] = (string) $e->getCode();
        }
    }

    return $answer;
}

/** The reconcile of the races 5, 7 and 20: the real one, or the wrong shape named in WP11_RECONCILE. */
function wp11cReconcileRow(string $doctorId): array
{
    $shape = getenv('WP11_RECONCILE') ?: null;
    if ($shape !== null) {
        return (new ReconcileSlotsNaive($shape))->handle($doctorId);
    }

    return array_column(app(ReconcileSlots::class)->handle($doctorId)['kept'], 'release_to', 'id');
}

/** Bookability after a change of the doctor; with a wrong shape the column is written by hand and the slots by that shape. */
function wp11cBookabilityRow(string $doctorId): array
{
    if (getenv('WP11_RECONCILE')) {
        return wp11cReconcileRow($doctorId);
    }

    return array_column(app(RecomputeBookability::class)->handle($doctorId)['slots']['kept'], 'release_to', 'id');
}

function wp11cVersion(string $doctorId): int
{
    return (int) DB::table('doctor_calendars')->where('doctor_id', $doctorId)->value('version');
}

/**
 * Group D's save of the weekly plan: the version under the calendar lock, the new plan, the next version, the slots. The old
 * blocks are ended, not deleted: a DELETE would write `generated_from_template_id` to NULL on every slot of the block and so
 * wait for the hold by itself, and race 5 would say nothing about the reconcile.
 */
function wp11cSavePlan(string $doctorId, string $version, string $start, string $end): array
{
    CalendarLock::check($doctorId, $version);
    DB::table('schedule_templates')->where('doctor_id', $doctorId)->update(['valid_to' => '2027-01-15']);
    CalendarFixtures::block($doctorId, 7, $start, $end, values: ['valid_from' => '2027-01-16']);
    CalendarLock::raise($doctorId);

    return wp11cReconcileRow($doctorId);
}

/** Group E1's publish: the locks, the mark, the WP-03 check once more, the slots of every member, the new version. */
function wp11cPublish(string $shiftId, string $version): void
{
    $members = ShiftLock::take($shiftId, $version);
    CalendarFixtures::publish($shiftId);
    foreach ($members as $doctorId) {
        DB::select('SELECT duty_shift_overlap_refuse(m.doctor_id, s.starts_at, s.ends_at) FROM duty_shift_members m JOIN duty_shifts s ON s.id = m.duty_shift_id
            WHERE s.id = ?::uuid AND m.doctor_id = ?::uuid', [$shiftId, $doctorId]);
        app(ReconcileSlots::class)->handle($doctorId);
    }
    ShiftLock::touch($shiftId);
}

/** Group E1's save of new times on a published shift. Without the guard: no second read, no version. */
function wp11cMoveShift(string $shiftId, string $version, string $from, string $to): void
{
    if (getenv('WP11_SHIFT_LOCK') === 'without') {
        $members = DB::table('duty_shift_members')->where('duty_shift_id', $shiftId)->pluck('doctor_id')->all();
        CalendarLock::takeAll($members);
    } else {
        $members = ShiftLock::take($shiftId, $version);
    }
    DB::table('duty_shifts')->where('id', $shiftId)->update(['starts_at' => CalendarFixtures::at($from), 'ends_at' => CalendarFixtures::at($to)]);
    foreach ($members as $doctorId) {
        app(ReconcileSlots::class)->handle($doctorId);
    }
    ShiftLock::touch($shiftId);
}

/** Group E2's approval of a swap: another duty doctor on the same seat. */
function wp11cSwap(string $shiftId, string $fromDoctorId, string $toDoctorId): void
{
    if (! in_array($fromDoctorId, ShiftLock::takeForSwap($shiftId, $fromDoctorId, $toDoctorId), true)) {
        throw new RuntimeException('the seat is gone');
    }
    DB::table('duty_shift_members')->where('duty_shift_id', $shiftId)->where('doctor_id', $fromDoctorId)->delete();
    CalendarFixtures::seat($shiftId, $toDoctorId);
    if (getenv('WP11_SHIFT_LOCK') !== 'without') {
        ShiftLock::touch($shiftId);
    }
    app(ReconcileSlots::class)->handle($fromDoctorId);
    app(ReconcileSlots::class)->handle($toDoctorId);
}

/** Free or taken slots of the doctor that overlap a live shift of the doctor. */
function wp11cInsideShift(string $doctorId): int
{
    return (int) DB::connection('wp11c_first')->scalar("SELECT count(*) FROM slots s JOIN duty_shift_members m ON m.doctor_id = s.doctor_id
        JOIN duty_shifts d ON d.id = m.duty_shift_id AND d.published_at IS NOT NULL AND d.status IN ('planned','active')
        WHERE s.doctor_id = ?::uuid AND s.status IN ('open','held','booked') AND s.during && tstzrange(d.starts_at, d.ends_at)", [$doctorId]);
}

it('race 4: of two saves of one weekly plan the second is refused as stale', function (string $level): void {
    $page = (string) wp11cOnFirst(fn (): int => wp11cVersion($this->doctor));
    $answer = wp11cRaceThenAgain($level,
        fn () => wp11cSavePlan($this->doctor, $page, '14:00', '15:00'),
        fn () => wp11cSavePlan($this->doctor, $page, '18:00', '19:00'),
        fn (): array => [], // the first save is what is there after the failure: compared below
    );

    expect($answer['waited'])->toBeTrue()
        ->and($answer['error'])->toBe(StaleWrite::CODE)
        ->and(wp11cOnFirst(fn (): array => CalendarFixtures::starts($this->doctor, '2027-01-17')))->toBe(['14:00', '14:30'])
        ->and(wp11cOnFirst(fn (): int => wp11cVersion($this->doctor)))->toBe((int) $page + 1);
})->with(WP11C_LEVELS);

it('races 5 and 7: hours are taken away while a patient takes the slot, the hold first', function (string $level, Closure $change): void {
    $answer = wp11cRaceThenAgain($level,
        fn () => CalendarFixtures::hold($this->slot),
        fn (): array => $change($this->doctor),
        fn (): int => wp11cVersion($this->doctor),
    );
    expect(wp11cOnFirst(fn (): array => CalendarFixtures::state($this->slot)))->toBe(['held', 'void']);

    // Let go, it does not come back on sale.
    wp11cCommitted(fn () => CalendarFixtures::release($this->slot));
    expect(wp11cOnFirst(fn (): array => CalendarFixtures::state($this->slot)))->toBe(['void', 'void'])
        ->and($answer['waited'])->toBeTrue()
        ->and($answer['error'])->toBeNull()
        ->and($answer['value'])->toBe([$this->slot => 'void']);
})->with(WP11C_LEVELS)->with([
    'race 5, a plan save' => [fn (string $doctorId): array => wp11cSavePlan($doctorId, (string) wp11cVersion($doctorId), '14:00', '15:00')],
    'race 7, a leave' => [function (string $doctorId): array {
        CalendarLock::check($doctorId, (string) wp11cVersion($doctorId));
        CalendarFixtures::exception($doctorId, 'leave', '2027-01-17 09:45', '2027-01-18 00:00');
        CalendarLock::raise($doctorId);

        return wp11cReconcileRow($doctorId);
    }],
]);

it('races 5 and 7, the other way round: the hours are gone first, the hold finds no free slot', function (string $level): void {
    $answer = wp11cRaceThenAgain($level,
        fn () => wp11cSavePlan($this->doctor, (string) wp11cVersion($this->doctor), '14:00', '15:00'),
        fn (): int => CalendarFixtures::hold($this->slot),
        fn (): array => [],
    );

    expect($answer['waited'])->toBeTrue()
        ->and($answer['value'])->toBe(0)
        ->and(wp11cOnFirst(fn (): array => CalendarFixtures::state($this->slot)))->toBe(['void', 'void']);
})->with(WP11C_LEVELS);

it('a reconcile with nothing to change does not wait for a patient, and what the patient does stays right', function (string $level, bool $held, bool $marked, string $act, array $ends): void {
    wp11cCommitted(function () use ($held, $marked): void {
        if ($held) {
            CalendarFixtures::hold($this->slot);
        }
        if ($marked) {
            CalendarFixtures::exception($this->doctor, 'leave', '2027-01-17 10:00', '2027-01-17 10:30');
            app(ReconcileSlots::class)->handle($this->doctor);
        }
    });
    $answer = wp11cRace($level,
        fn () => CalendarFixtures::{$act}($this->slot),
        fn (): array => array_column(app(ReconcileSlots::class)->handle($this->doctor)['kept'], 'release_to', 'id'),
    );

    // It ran before the patient's commit, so a marked slot that is being let go is still in its list.
    expect($answer)->toBe(['waited' => false, 'value' => $marked ? [$this->slot => 'void'] : [], 'error' => null])
        ->and(wp11cOnFirst(fn (): array => CalendarFixtures::state($this->slot)))->toBe($ends)
        ->and(wp11cCommitted(fn (): array => app(ReconcileSlots::class)->handle($this->doctor)))
        ->toBe(['kept' => [], 'made' => 0, 'withdrawn' => 0, 'blocked' => 0, 'reopened' => 0]);
})->with(WP11C_LEVELS)->with([
    'a free slot is taken' => [false, false, 'hold', ['held', 'open']],
    'a slot in the plan is let go' => [true, false, 'release', ['open', 'open']],
    'a slot outside the plan is let go' => [true, true, 'release', ['void', 'void']],
]);

it('race 6: two reconciles of one doctor make each slot once and neither fails', function (string $level): void {
    wp11cCommitted(function (): void {
        CalendarFixtures::everyDay($this->doctor, '16:00', '17:00');
    });
    $reconcile = fn (): int => app(ReconcileSlots::class)->handle($this->doctor)['made'];
    $answer = wp11cRaceThenAgain($level, $reconcile, $reconcile, fn (): array => []);

    $starts = wp11cOnFirst(fn (): array => CalendarFixtures::starts($this->doctor));
    expect($answer['waited'])->toBeTrue()
        ->and($answer['error'])->toBeNull()
        ->and($answer['value'])->toBe(0)
        ->and($starts)->toBe(array_values(array_unique($starts)))
        ->and(count($starts))->toBeGreaterThan(64);
})->with(WP11C_LEVELS);

it('race 6 as the job runs it: a serialization failure is repeated by the job itself and nothing is left of the first try', function (): void {
    wp11cCommitted(fn () => CalendarFixtures::everyDay($this->doctor, '16:00', '17:00'));
    $answer = wp11cRace('REPEATABLE READ',
        fn (): array => app(ReconcileSlots::class)->handle($this->doctor),
        function (): string {
            DB::commit(); // the job opens its own transaction
            (new ReconcileDoctorSlotsJob($this->doctor))->handle(app(ReconcileSlots::class));
            DB::beginTransaction();

            return 'done';
        },
    );

    $starts = wp11cOnFirst(fn (): array => CalendarFixtures::starts($this->doctor));
    expect($answer)->toBe(['waited' => true, 'value' => 'done', 'error' => null])
        ->and($starts)->toBe(array_values(array_unique($starts)));
});

it('race 8: a publish meets a hold inside the shift, the hold first: the publish is refused', function (string $level): void {
    $shift = wp11cCommitted(fn (): string => CalendarFixtures::shift([$this->doctor], '2027-01-17 09:30', '2027-01-17 13:00', published: false));
    $version = wp11cOnFirst(fn (): ?string => ETag::of('duty_shifts', $shift));
    $answer = wp11cRaceThenAgain($level,
        fn () => CalendarFixtures::hold($this->slot),
        fn () => wp11cPublish($shift, (string) $version),
        fn (): ?string => DB::table('duty_shifts')->where('id', $shift)->value('published_at'),
    );

    expect($answer['waited'])->toBeTrue()
        ->and($answer['error'])->toBe('23514')
        ->and(DB::connection('wp11c_first')->table('duty_shifts')->where('id', $shift)->value('published_at'))->toBeNull()
        ->and(wp11cOnFirst(fn (): array => CalendarFixtures::state($this->slot)))->toBe(['held', 'open']);
})->with(WP11C_LEVELS);

it('race 8, the publish first: the hold finds no free slot', function (string $level): void {
    $shift = wp11cCommitted(fn (): string => CalendarFixtures::shift([$this->doctor], '2027-01-17 09:30', '2027-01-17 13:00', published: false));
    $version = wp11cOnFirst(fn (): ?string => ETag::of('duty_shifts', $shift));
    $answer = wp11cRaceThenAgain($level, fn () => wp11cPublish($shift, (string) $version), fn (): int => CalendarFixtures::hold($this->slot), fn (): array => []);

    expect($answer['waited'])->toBeTrue()
        ->and($answer['value'])->toBe(0)
        ->and(wp11cInsideShift($this->doctor))->toBe(0)
        ->and(wp11cOnFirst(fn (): array => CalendarFixtures::starts($this->doctor, '2027-01-17')))->toBe(['09:00']);
})->with(WP11C_LEVELS);

it('race 9: a publish and the night reconcile leave no free slot inside the shift, whichever comes first', function (string $level, bool $publishFirst): void {
    // The night run has slots to make on the very day of the shift.
    $shift = wp11cCommitted(function (): string {
        CalendarFixtures::block($this->doctor, 7, '11:30', '13:30');

        return CalendarFixtures::shift([$this->doctor], '2027-01-17 09:30', '2027-01-17 13:00', published: false);
    });
    $version = (string) wp11cOnFirst(fn (): ?string => ETag::of('duty_shifts', $shift));
    $publish = fn () => wp11cPublish($shift, $version);
    $night = function (): void {
        app(ReconcileSlots::class)->handle($this->doctor);
    };
    $answer = wp11cRaceThenAgain($level, $publishFirst ? $publish : $night, $publishFirst ? $night : $publish, fn (): array => []);

    expect($answer['waited'])->toBeTrue()
        ->and($answer['error'])->toBeNull()
        ->and(wp11cInsideShift($this->doctor))->toBe(0)
        ->and(wp11cOnFirst(fn (): array => CalendarFixtures::starts($this->doctor, '2027-01-17')))->toBe(['09:00', '13:00']);
})->with(WP11C_LEVELS)->with(['the publish first' => true, 'the night first' => false]);

it('race 13: bookability is lost while a hold is being let go: the slot never ends open', function (string $level, Closure $lose, string $ends): void {
    wp11cCommitted(fn () => CalendarFixtures::hold($this->slot));
    $answer = wp11cRaceThenAgain($level,
        fn () => CalendarFixtures::release($this->slot),
        function () use ($lose): array {
            $lose($this->doctor);

            return wp11cBookabilityRow($this->doctor);
        },
        fn (): array => (array) DB::table('doctors')->where('id', $this->doctor)->first(['status', 'is_bookable', 'credentials_valid_until']),
    );

    expect(wp11cOnFirst(fn (): array => CalendarFixtures::state($this->slot)))->toBe([$ends, $ends])
        ->and($answer['waited'])->toBeTrue()
        ->and($answer['error'])->toBeNull();
})->with(WP11C_LEVELS)->with([
    'a suspension' => [fn (string $id) => DB::table('doctors')->where('id', $id)->update(['status' => 'suspended', 'is_bookable' => false]), 'blocked'],
    'a reviewer rejects the registration' => [fn (string $id) => DB::table('doctor_credentials')->where('doctor_id', $id)->update(['status' => 'rejected', 'check_note' => 'The number is not in the register.']), 'void'],
]);

it('race 13, the other way round: bookability is lost first, the release that waited ends as the mark says', function (string $level): void {
    wp11cCommitted(fn () => CalendarFixtures::hold($this->slot));
    $answer = wp11cRaceThenAgain($level,
        function (): void {
            DB::table('doctors')->where('id', $this->doctor)->update(['status' => 'suspended', 'is_bookable' => false]);
            wp11cBookabilityRow($this->doctor);
        },
        fn (): int => CalendarFixtures::release($this->slot),
        fn (): array => [],
    );

    expect($answer['waited'])->toBeTrue()
        ->and($answer['value'])->toBe(1)
        ->and(wp11cOnFirst(fn (): array => CalendarFixtures::state($this->slot)))->toBe(['blocked', 'blocked']);
})->with(WP11C_LEVELS);

it('race 20: a suspension meets a hold being taken: held with its mark, then blocked, then open again', function (string $level): void {
    $answer = wp11cRaceThenAgain($level,
        fn () => CalendarFixtures::hold($this->slot),
        function (): array {
            DB::table('doctors')->where('id', $this->doctor)->update(['status' => 'suspended', 'is_bookable' => false]);

            return wp11cBookabilityRow($this->doctor);
        },
        fn (): string => DB::table('doctors')->where('id', $this->doctor)->value('status'),
    );
    expect(wp11cOnFirst(fn (): array => CalendarFixtures::state($this->slot)))->toBe(['held', 'blocked']);

    wp11cCommitted(fn () => CalendarFixtures::release($this->slot));
    expect(wp11cOnFirst(fn (): array => CalendarFixtures::state($this->slot)))->toBe(['blocked', 'blocked'])
        ->and($answer['waited'])->toBeTrue()
        ->and($answer['error'])->toBeNull()
        ->and($answer['value'])->toBe([$this->slot => 'blocked']);

    wp11cCommitted(function (): void {
        DB::table('doctors')->where('id', $this->doctor)->update(['status' => 'approved', 'is_bookable' => true]);
        wp11cBookabilityRow($this->doctor);
    });
    expect(wp11cOnFirst(fn (): array => CalendarFixtures::state($this->slot)))->toBe(['open', 'open']);
})->with(WP11C_LEVELS);

it('race 36: a swap comes in while the times of the shift are saved: the older page is refused', function (string $level): void {
    [$shift, $new] = wp11cCommitted(function (): array {
        $new = CalendarFixtures::doctor();
        CalendarFixtures::block($new, 7, '09:00', '15:00');
        app(ReconcileSlots::class)->handle($new);
        $shift = CalendarFixtures::shift([$this->doctor], '2027-01-17 09:00', '2027-01-17 11:00');
        app(ReconcileSlots::class)->handle($this->doctor);

        return [$shift, $new];
    });
    $page = (string) wp11cOnFirst(fn (): ?string => ETag::of('duty_shifts', $shift));
    $answer = wp11cRaceThenAgain($level,
        fn () => wp11cSwap($shift, $this->doctor, $new),
        fn () => wp11cMoveShift($shift, $page, '2027-01-17 09:00', '2027-01-17 14:00'),
        fn (): array => [],
    );

    expect(wp11cInsideShift($new))->toBe(0)
        ->and(wp11cInsideShift($this->doctor))->toBe(0)
        ->and($answer['waited'])->toBeTrue()
        ->and($answer['error'])->toBe(StaleWrite::CODE)
        ->and(wp11cOnFirst(fn (): array => CalendarFixtures::starts($new, '2027-01-17')))->toBe(['11:00', '11:30', '12:00', '12:30', '13:00', '13:30', '14:00', '14:30']);
})->with(WP11C_LEVELS);

it('race 36, the times first: the doctor who comes in gets the final times', function (string $level): void {
    [$shift, $new] = wp11cCommitted(function (): array {
        $new = CalendarFixtures::doctor();
        CalendarFixtures::block($new, 7, '09:00', '15:00');
        app(ReconcileSlots::class)->handle($new);
        $shift = CalendarFixtures::shift([$this->doctor], '2027-01-17 09:00', '2027-01-17 11:00');
        app(ReconcileSlots::class)->handle($this->doctor);

        return [$shift, $new];
    });
    $page = (string) wp11cOnFirst(fn (): ?string => ETag::of('duty_shifts', $shift));
    $answer = wp11cRaceThenAgain($level,
        fn () => wp11cMoveShift($shift, $page, '2027-01-17 09:00', '2027-01-17 14:00'),
        fn () => wp11cSwap($shift, $this->doctor, $new),
        fn (): array => [],
    );

    expect(wp11cInsideShift($new))->toBe(0)
        ->and($answer['waited'])->toBeTrue()
        ->and($answer['error'])->toBeNull()
        ->and(wp11cOnFirst(fn (): array => CalendarFixtures::starts($new, '2027-01-17')))->toBe(['14:00', '14:30'])
        ->and(wp11cOnFirst(fn (): array => CalendarFixtures::starts($this->doctor, '2027-01-17')))->toBe(['09:00', '09:30', '10:00', '10:30']);
})->with(WP11C_LEVELS);
