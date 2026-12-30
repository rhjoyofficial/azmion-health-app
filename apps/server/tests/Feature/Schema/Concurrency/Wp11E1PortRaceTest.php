<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Modules\Doctors\Support\DutyAvailabilityPort;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\RaceDoctors;
use Tests\Support\RosterFixtures;

/*
 * The port of the queue and of the calls, called on its own (plan-WP-11 decision 44): a caller that holds no lock on the
 * seat. A doctor is stopped at the moment a consult ends or a new one is offered; the stop has written and not committed.
 * The port must wait, read the seat again and leave it alone: `false`. Were the seat read before the wait, the end of the
 * consult would find `busy`, wait only inside the move, and put a suspended doctor on duty again (off to available is a
 * move a doctor may make), and an offer would end in an error in place of `false`.
 *
 * Two connections that commit, as in Wp11E1RaceTest: the parent writes and holds, the child runs the port, and the parent
 * commits when the server says that the child waits.
 */

beforeEach(function (): void {
    TestClock::install('2027-01-17 03:00:00');
    $this->marker = (string) Str::uuid7();
    usleep(2_000);
    $default = config('database.default');
    foreach (['wp11e1p_first', 'wp11e1p_look'] as $name) {
        config(["database.connections.{$name}" => config("database.connections.{$default}")]);
        DB::purge($name);
    }
    $this->memberId = wp11e1p_on(fn (): string => DB::transaction(function (): string {
        $duty = RosterFixtures::doctor(['DUT'], 'Duty');

        return RosterFixtures::seat(RosterFixtures::live(RosterFixtures::doctor(['SUP'], 'Boss'), [$duty]), $duty)->id;
    }));
});

afterEach(function (): void {
    DB::connection('wp11e1p_first')->rollBack(0);
    $pdo = DB::connection('wp11e1p_first')->getPdo();
    $pdo->exec('SET session_replication_role = replica');
    $tables = $pdo->query("SELECT c.relname FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.atttypid = 'uuid'::regtype
        WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition")->fetchAll(PDO::FETCH_COLUMN);
    RaceDoctors::delete($pdo, $this->marker);
    foreach ($tables as $table) {
        $pdo->prepare("DELETE FROM \"{$table}\" WHERE id >= ?::uuid")->execute([$this->marker]);
    }
    foreach (['doctor_specialities' => 'doctor_id', 'doctor_calendars' => 'doctor_id', 'user_two_factor' => 'user_id'] as $table => $column) {
        $pdo->prepare("DELETE FROM {$table} WHERE {$column} >= ?::uuid")->execute([$this->marker]);
    }
    DB::purge('wp11e1p_first');
    DB::purge('wp11e1p_look');
});

/** Runs $work with the parent's race connection as the default one. */
function wp11e1p_on(Closure $work): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('wp11e1p_first');
    try {
        return $work();
    } finally {
        DB::setDefaultConnection($default);
    }
}

function wp11e1p_set(string $memberId, string $availability): void
{
    DB::connection('wp11e1p_first')->table('duty_shift_members')->where('id', $memberId)->update(['availability' => $availability]);
}

/**
 * The stop is written and held, the port runs in its own process until it waits (or has ended), then the stop commits.
 *
 * @return array{waited: bool, moved: bool|null, error: string|null}
 */
function wp11e1p_race(string $level, string $memberId, Closure $port): array
{
    $first = DB::connection('wp11e1p_first');
    $first->beginTransaction();
    wp11e1p_set($memberId, 'off');

    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP) ?: throw new RuntimeException('no socket pair');
    $pid = pcntl_fork();
    if ($pid === 0) {
        wp11e1p_child($pair[1], $level, $port);
    }
    fclose($pair[1]);
    $backend = (int) trim((string) fgets($pair[0]));
    stream_set_blocking($pair[0], false);
    [$waited, $answer, $deadline] = [false, '', hrtime(true) + 15_000_000_000];
    while (! $waited && $answer === '' && ! feof($pair[0]) && hrtime(true) < $deadline) {
        usleep(2_000);
        $answer .= (string) stream_get_contents($pair[0]);
        $waited = (bool) DB::connection('wp11e1p_look')->scalar('SELECT cardinality(pg_blocking_pids(?)) > 0', [$backend]);
    }

    $first->commit();
    stream_set_blocking($pair[0], true);
    $answer .= (string) stream_get_contents($pair[0]);
    fclose($pair[0]);
    pcntl_waitpid($pid, $status);

    return ['waited' => $waited, ...json_decode($answer, true, flags: JSON_THROW_ON_ERROR)];
}

/** The child side; ends with SIGKILL, so no inherited connection is closed under the parent. */
function wp11e1p_child(mixed $socket, string $level, Closure $port): never
{
    $inherited = array_map(fn ($connection): array => [$connection->getRawPdo(), $connection->getRawReadPdo()], DB::getConnections());
    $result = ['moved' => null, 'error' => 'the child gave no answer'];
    try {
        config(['database.connections.wp11e1p_child' => [...config('database.connections.wp11e1p_first'), 'isolation_level' => strtolower($level)]]);
        DB::setDefaultConnection('wp11e1p_child');
        DB::statement("SET lock_timeout = '10s'");
        fwrite($socket, DB::scalar('SELECT pg_backend_pid()')."\n");
        $result = ['moved' => $port(app(DutyAvailabilityPort::class)), 'error' => null];
    } catch (Throwable $e) {
        $result['error'] = $e::class.': '.$e->getMessage();
    } finally {
        fwrite($socket, json_encode($result, JSON_THROW_ON_ERROR));
        fflush($socket);
        posix_kill(posix_getpid(), SIGKILL);
    }
    exit(1); // not reached
}

it('leaves a doctor off who was stopped meanwhile, though its caller holds no lock', function (string $level, string $was, Closure $port): void {
    wp11e1p_set($this->memberId, 'available');
    wp11e1p_set($this->memberId, $was);
    $answer = wp11e1p_race($level, $this->memberId, fn (DutyAvailabilityPort $on): bool => $port($on, $this->memberId));

    expect($answer)->toBe(['waited' => true, 'moved' => false, 'error' => null])
        ->and(DB::connection('wp11e1p_look')->table('duty_shift_members')->where('id', $this->memberId)->value('availability'))->toBe('off')
        ->and(DB::connection('wp11e1p_look')->table('duty_status_events')->where('duty_shift_member_id', $this->memberId)->count())->toBe(0);
})->with(['READ COMMITTED', 'REPEATABLE READ'])->with([
    'the consult ends' => ['busy', fn (DutyAvailabilityPort $on, string $id): bool => $on->markFree($id)],
    'a consult starts' => ['available', fn (DutyAvailabilityPort $on, string $id): bool => $on->markBusy($id)],
    'no answer to an offer' => ['available', fn (DutyAvailabilityPort $on, string $id): bool => $on->markAway($id, 'offer not answered')],
]);
