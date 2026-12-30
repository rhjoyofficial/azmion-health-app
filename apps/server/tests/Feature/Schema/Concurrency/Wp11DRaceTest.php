<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Doctors\Actions\Schedule\AddScheduleException;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Actions\Schedule\RemoveScheduleException;
use App\Modules\Doctors\Actions\Schedule\SaveWeeklyPlan;
use App\Modules\Doctors\Enums\ExceptionKind;
use App\Modules\Doctors\Events\DoctorScheduleClashFound;
use App\Modules\Doctors\Support\DoctorProblem;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\CalendarFixtures;
use Tests\Support\RaceDoctors;
use Tests\Support\ScheduleFixtures;

/*
 * The races of group D over its real Actions (plan-WP-11, Proof, numbers 4, 5 and 7, and the pairs of this group): two
 * connections that commit, at READ COMMITTED and at REPEATABLE READ. The order is fixed without a clock: FIRST writes on the
 * parent's connection and stays uncommitted; SECOND starts in a forked child; the parent sees in the database that the child
 * waits for a lock; only then FIRST commits. A SECOND that is refused with a serialization error must have left nothing
 * behind, and is then run once more, by itself, to the same end state.
 *
 * The slot is Sunday 17 January 2027, 10:00 in Dhaka, of a doctor who works on Sundays 09:00 to 11:00.
 */

const WP11D_LEVELS = ['READ COMMITTED', 'REPEATABLE READ'];

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    $this->marker = (string) Str::uuid7();
    usleep(2_000);
    $default = config('database.default');
    foreach (['wp11d_first', 'wp11d_look'] as $name) {
        config(["database.connections.{$name}" => config("database.connections.{$default}")]);
        DB::purge($name);
    }
    // The children read the settings on their own connections, so the definitions are committed too, unless they are there.
    $this->definitions = wp11d_committed(function (): bool {
        $missing = DB::table('setting_definitions')->doesntExist();
        if ($missing) {
            (new SettingDefinitionSeeder)->run();
        }

        return $missing;
    });
    [$this->doctor, $this->slot, $this->login] = wp11d_committed(function (): array {
        $doctorId = CalendarFixtures::doctor();
        CalendarFixtures::block($doctorId, 7, '09:00', '11:00');
        app(ReconcileSlots::class)->handle($doctorId);

        return [$doctorId, CalendarFixtures::slotAt($doctorId, '2027-01-17 10:00'), User::query()->findOrFail(DB::table('doctors')->where('id', $doctorId)->value('user_id'))];
    });
});

afterEach(function (): void {
    DB::connection('wp11d_first')->rollBack(0);
    $pdo = DB::connection('wp11d_first')->getPdo();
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
    DB::purge('wp11d_first');
    DB::purge('wp11d_look');
});

/** Runs $work with the parent's race connection as the default one. */
function wp11d_onFirst(Closure $work): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('wp11d_first');
    try {
        return $work();
    } finally {
        DB::setDefaultConnection($default);
    }
}

function wp11d_committed(Closure $work): mixed
{
    return wp11d_onFirst(fn (): mixed => DB::transaction($work));
}

/** @return array{value: mixed, error: string|null} what $work gave, or how it was refused */
function wp11d_outcome(Closure $work): array
{
    try {
        return ['value' => $work(), 'error' => null];
    } catch (StaleWrite) {
        return ['value' => null, 'error' => StaleWrite::CODE];
    } catch (DoctorProblem $problem) {
        return ['value' => null, 'error' => $problem->problem];
    } catch (Throwable $e) {
        // A DeadlockException of the framework is a PDOException with code 0; the SQLSTATE stands in the one it wraps.
        for ($cause = $e; $cause !== null && ! ($cause instanceof PDOException && is_string($cause->getCode())); $cause = $cause->getPrevious()) {
        }

        return ['value' => null, 'error' => $cause !== null ? (string) $cause->getCode() : $e::class.': '.$e->getMessage()];
    }
}

/**
 * $first writes and stays uncommitted, $second runs in a child until it waits, $first commits. A serialization error of the
 * second leaves nothing behind, and then the second runs again by itself.
 *
 * @return array{waited: bool, value: mixed, error: string|null, first: mixed}
 */
function wp11d_race(string $level, string $doctorId, Closure $first, Closure $second): array
{
    $one = DB::connection('wp11d_first');
    $one->beginTransaction();
    $one->statement("SET TRANSACTION ISOLATION LEVEL {$level}");
    $firstValue = wp11d_onFirst($first);

    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP) ?: throw new RuntimeException('no socket pair');
    $pid = pcntl_fork();
    if ($pid === 0) {
        wp11d_child($pair, $level, $second); // never returns
    }
    fclose($pair[1]);
    $socket = $pair[0];
    $backend = (int) trim((string) fgets($socket));
    $waited = false;
    $answer = '';
    $deadline = hrtime(true) + 15_000_000_000;
    stream_set_blocking($socket, false);
    while (hrtime(true) < $deadline && ! $waited) {
        $answer .= (string) stream_get_contents($socket);
        if ($answer !== '' || feof($socket)) {
            break;
        }
        $waited = DB::connection('wp11d_look')->scalar('SELECT cardinality(pg_blocking_pids(?)) > 0', [$backend]);
        usleep(2_000);
    }
    $one->commit();
    $rows = fn (): array => wp11d_onFirst(fn (): array => ScheduleFixtures::rows($doctorId));
    $before = $level === 'REPEATABLE READ' ? $rows() : null;
    stream_set_blocking($socket, true);
    $answer .= (string) stream_get_contents($socket);
    fclose($socket);
    pcntl_waitpid($pid, $status);
    $outcome = json_decode($answer, true, flags: JSON_THROW_ON_ERROR);

    if ($level === 'REPEATABLE READ' && $outcome['error'] === '40001') {
        expect($rows())->toEqual($before, 'the loser left something behind');
        $outcome = wp11d_outcome(fn (): mixed => wp11d_committed($second));
    }

    return ['waited' => $waited, 'first' => $firstValue, ...$outcome];
}

/** @param array{0: resource, 1: resource} $pair */
function wp11d_child(array $pair, string $level, Closure $work): never
{
    // The child never touches the inherited connections and ends with SIGKILL, so none of them is closed under the parent.
    fclose($pair[0]);
    $inherited = array_map(fn ($connection): array => [$connection->getRawPdo(), $connection->getRawReadPdo()], DB::getConnections());
    $outcome = ['value' => null, 'error' => 'the child gave no answer'];
    try {
        config(['database.connections.wp11d_child' => [...config('database.connections.wp11d_first'), 'isolation_level' => strtolower($level)]]);
        DB::setDefaultConnection('wp11d_child');
        DB::statement("SET lock_timeout = '10s'");
        fwrite($pair[1], DB::scalar('SELECT pg_backend_pid()')."\n");
        // No transaction around it at READ COMMITTED: the Action runs as the application runs it, retries included.
        $outcome = wp11d_outcome($level === 'READ COMMITTED' ? $work : fn (): mixed => DB::transaction($work));
    } finally {
        fwrite($pair[1], json_encode($outcome, JSON_THROW_ON_ERROR));
        fflush($pair[1]);
        posix_kill(posix_getpid(), SIGKILL);
    }
    exit(1);
}

/** @return array{kept: list<string>, told: list<list<mixed>>} the save as the doctor's page sends it, with what it told the others */
function wp11d_savePlan(string $doctorId, User $actor, string $version, string $start, string $end): array
{
    return wp11d_told(fn (): array => app(SaveWeeklyPlan::class)->handle($doctorId, '2027-01-15', [ScheduleFixtures::block(7, $start, $end)], $version, $actor));
}

function wp11d_leave(string $doctorId, User $actor, ExceptionKind $kind = ExceptionKind::Leave, string $from = '2027-01-17 09:30', string $to = '2027-01-17 11:00'): array
{
    return wp11d_told(fn (): array => app(AddScheduleException::class)->handle($doctorId, ScheduleFixtures::exception($kind, $from, $to), $actor));
}

function wp11d_told(Closure $change): array
{
    $told = [];
    Event::listen(DoctorScheduleClashFound::class, function (DoctorScheduleClashFound $event) use (&$told): void {
        $told[] = [$event->cause, $event->slotIds];
    });
    $kept = array_column($change()['kept'], 'id');

    return ['kept' => $kept, 'told' => $told];
}

it('race 4: of two saves of one weekly plan the second is refused as stale', function (string $level): void {
    $answer = wp11d_race($level, $this->doctor,
        fn (): array => wp11d_savePlan($this->doctor, $this->login, '0', '14:00', '15:00'),
        fn (): array => wp11d_savePlan($this->doctor, $this->login, '0', '18:00', '19:00'),
    );

    expect([$answer['waited'], $answer['error']])->toBe([true, StaleWrite::CODE])
        ->and(wp11d_onFirst(fn (): array => CalendarFixtures::starts($this->doctor, '2027-01-17')))->toBe(['14:00', '14:30'])
        ->and(wp11d_onFirst(fn (): int => ScheduleFixtures::version($this->doctor)))->toBe(1);
})->with(WP11D_LEVELS);

it('races 5 and 7: the hours go while a patient takes the slot: it stays held, is listed and told, and is not sold again', function (string $level, string $cause): void {
    $answer = wp11d_race($level, $this->doctor,
        fn (): int => CalendarFixtures::hold($this->slot),
        fn (): array => $cause === 'plan_edit'
            ? wp11d_savePlan($this->doctor, $this->login, '0', '14:00', '15:00')
            : wp11d_leave($this->doctor, $this->login),
    );

    expect([$answer['waited'], $answer['error'], $answer['first']])->toBe([true, null, 1])
        ->and(wp11d_onFirst(fn (): array => CalendarFixtures::state($this->slot)))->toBe(['held', 'void'])
        ->and($answer['value']['kept'])->toBe([$this->slot]);
    if ($level === 'READ COMMITTED') { // the second run of the other level commits inside the test's own transaction manager
        expect($answer['value']['told'])->toBe([[$cause, [$this->slot]]]);
    }
    wp11d_committed(fn (): int => CalendarFixtures::release($this->slot));
    expect(wp11d_onFirst(fn (): array => CalendarFixtures::state($this->slot)))->toBe(['void', 'void']);
})->with(WP11D_LEVELS)->with(['plan_edit', 'leave']);

it('races 5 and 7, the other order: the hours went first, and the patient finds no free slot', function (string $level, string $cause): void {
    $answer = wp11d_race($level, $this->doctor,
        fn (): array => $cause === 'plan_edit'
            ? wp11d_savePlan($this->doctor, $this->login, '0', '14:00', '15:00')
            : wp11d_leave($this->doctor, $this->login),
        fn (): int => CalendarFixtures::hold($this->slot),
    );

    expect([$answer['waited'], $answer['error'], $answer['value']])->toBe([true, null, 0])
        ->and(wp11d_onFirst(fn (): array => CalendarFixtures::state($this->slot)))->toBe(['void', 'void']);
})->with(WP11D_LEVELS)->with(['plan_edit', 'leave']);

it('a plan and extra hours saved at the same moment never lie over each other', function (string $level, bool $isPlanFirst): void {
    $plan = fn (): array => wp11d_savePlan($this->doctor, $this->login, '0', '14:00', '15:00');
    $extra = fn (): array => wp11d_leave($this->doctor, $this->login, ExceptionKind::ExtraHours, '2027-01-17 14:30', '2027-01-17 15:30');
    $answer = wp11d_race($level, $this->doctor, $isPlanFirst ? $plan : $extra, $isPlanFirst ? $extra : $plan);

    // The plan that comes second is from a page without the extra hours, so it is stale before it is compared.
    expect([$answer['waited'], $answer['error']])->toBe([true, $isPlanFirst ? 'overlaps_working_hours' : StaleWrite::CODE])
        ->and(wp11d_onFirst(fn (): array => CalendarFixtures::starts($this->doctor, '2027-01-17')))
        ->toBe($isPlanFirst ? ['14:00', '14:30'] : ['09:00', '09:30', '10:00', '10:30', '14:30', '15:00']);
})->with(WP11D_LEVELS)->with(['plan first' => true, 'extra hours first' => false]);

it('two clicks on one leave make one leave, and two removals take it away once', function (string $level): void {
    $answer = wp11d_race($level, $this->doctor, fn (): array => wp11d_leave($this->doctor, $this->login), fn (): array => wp11d_leave($this->doctor, $this->login));
    $ids = wp11d_onFirst(fn (): array => DB::table('schedule_exceptions')->where('doctor_id', $this->doctor)->pluck('id')->all());
    expect([$answer['waited'], $answer['error'], count($ids)])->toBe([true, 'already_there', 1]);

    $remove = fn (): int => app(RemoveScheduleException::class)->handle($this->doctor, $ids[0], $this->login)['version'];
    $answer = wp11d_race($level, $this->doctor, $remove, $remove);
    expect($answer['waited'])->toBeTrue()
        ->and($answer['error'])->toContain('ModelNotFoundException')
        ->and(wp11d_onFirst(fn (): array => CalendarFixtures::starts($this->doctor, '2027-01-17')))->toBe(['09:00', '09:30', '10:00', '10:30'])
        ->and(wp11d_onFirst(fn (): int => ScheduleFixtures::version($this->doctor)))->toBe(2);
})->with(WP11D_LEVELS);
