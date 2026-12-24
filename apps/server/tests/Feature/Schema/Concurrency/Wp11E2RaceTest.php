<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Http\StaleWrite;
use App\Core\Time\DhakaTime;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Doctors\Actions\Roster\AddShiftMember;
use App\Modules\Doctors\Actions\Roster\CancelShift;
use App\Modules\Doctors\Actions\Roster\RemoveShiftMember;
use App\Modules\Doctors\Actions\Roster\SaveShift;
use App\Modules\Doctors\Actions\Roster\Swap\AnswerShiftSwap;
use App\Modules\Doctors\Actions\Roster\Swap\WithdrawShiftSwap;
use App\Modules\Doctors\Actions\Roster\TickShifts;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use App\Modules\Doctors\Support\CalendarLock;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CalendarFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\SwapFixtures;

/*
 * The races of swap and give-up requests (plan-WP-11, Proof, numbers 32, 33, 34 and 36, and those of the attack list of
 * group E2) with the REAL Actions, on two connections that commit, at READ COMMITTED and at REPEATABLE READ.
 *
 * The harness is the one of Wp11E1RaceTest: FIRST writes on the parent's connection and leaves it uncommitted, SECOND runs
 * in a forked child until the server says that it waits for a lock, then FIRST commits. `waited` is part of what is
 * expected: a guard that takes no lock would answer without waiting.
 */

const WP11E2R_LEVELS = ['READ COMMITTED', 'REPEATABLE READ'];

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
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

    $this->marker = (string) Str::uuid7();
    usleep(2_000);
    $default = config('database.default');
    foreach (['wp11e2r_first', 'wp11e2r_look'] as $name) {
        config(["database.connections.{$name}" => config("database.connections.{$default}")]);
        DB::purge($name);
    }
    $this->definitions = wp11e2r_committed(function (): bool {
        $missing = DB::table('setting_definitions')->doesntExist();
        if ($missing) {
            (new SettingDefinitionSeeder)->run();
        }

        return $missing;
    });
    [$this->ops, $this->boss, $this->duty, $this->other, $this->shift] = wp11e2r_committed(function (): array {
        $boss = RosterFixtures::doctor(['SUP'], 'Boss');
        $duty = RosterFixtures::doctor(['DUT'], 'Duty');

        return [User::factory()->kind('staff')->create(), $boss, $duty, RosterFixtures::doctor(['DUT'], 'Other'), RosterFixtures::live($boss, [$duty])];
    });
    /** The request that waits for a decision. */
    $this->request = fn (): DutyShiftSwapRequest => wp11e2r_committed(fn (): DutyShiftSwapRequest => SwapFixtures::accepted($this->shift, $this->duty, $this->other));
});

afterEach(function (): void {
    DB::connection('wp11e2r_first')->rollBack(0);
    $pdo = DB::connection('wp11e2r_first')->getPdo();
    $pdo->exec('SET session_replication_role = replica');
    $tables = $pdo->query("SELECT c.relname FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.atttypid = 'uuid'::regtype
        WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition")->fetchAll(PDO::FETCH_COLUMN);
    // By the login: the id of a doctor comes from the clock of the database, which may stand behind the marker.
    foreach (['doctor_specialities', 'doctor_calendars'] as $table) {
        $pdo->prepare("DELETE FROM {$table} WHERE doctor_id IN (SELECT id FROM doctors WHERE user_id >= ?::uuid)")->execute([$this->marker]);
    }
    $pdo->prepare('DELETE FROM doctors WHERE user_id >= ?::uuid')->execute([$this->marker]);
    foreach ($tables as $table) {
        $pdo->prepare("DELETE FROM \"{$table}\" WHERE id >= ?::uuid")->execute([$this->marker]);
    }
    $pdo->prepare('DELETE FROM user_two_factor WHERE user_id >= ?::uuid')->execute([$this->marker]);
    if ($this->definitions) {
        $pdo->exec('DELETE FROM setting_definitions');
    }
    DB::purge('wp11e2r_first');
    DB::purge('wp11e2r_look');
});

/** Runs $work with the parent's race connection as the default one. */
function wp11e2r_on(Closure $work): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('wp11e2r_first');
    try {
        return $work();
    } finally {
        DB::setDefaultConnection($default);
    }
}

function wp11e2r_committed(Closure $work): mixed
{
    return wp11e2r_on(fn (): mixed => DB::transaction($work));
}

/**
 * $first stays uncommitted until $second, in its own process, waits for it (or has ended).
 *
 * @return array{waited: bool, value: mixed, error: string|null}
 */
function wp11e2r_race(string $level, Closure $first, Closure $second): array
{
    $one = DB::connection('wp11e2r_first');
    $one->beginTransaction();
    $one->statement("SET TRANSACTION ISOLATION LEVEL {$level}");
    wp11e2r_on($first);

    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP) ?: throw new RuntimeException('no socket pair');
    $pid = pcntl_fork();
    if ($pid === 0) {
        wp11e2r_child($pair[1], $level, $second);
    }
    fclose($pair[1]);
    $socket = $pair[0];
    $backend = (int) trim((string) fgets($socket));
    $waited = false;
    $deadline = hrtime(true) + 15_000_000_000;
    stream_set_blocking($socket, false);
    $answer = '';
    while (hrtime(true) < $deadline) {
        $answer .= (string) stream_get_contents($socket);
        if ($answer !== '' || feof($socket)) {
            break;
        }
        if ($waited = (bool) DB::connection('wp11e2r_look')->scalar('SELECT cardinality(pg_blocking_pids(?)) > 0', [$backend])) {
            break;
        }
        usleep(2_000);
    }

    wp11e2r_on(fn () => $one->commit());
    stream_set_blocking($socket, true);
    $answer .= (string) stream_get_contents($socket);
    fclose($socket);
    pcntl_waitpid($pid, $status);

    return ['waited' => $waited, ...json_decode($answer, true, flags: JSON_THROW_ON_ERROR)];
}

/** The child side; ends with SIGKILL, so no inherited connection is closed under the parent. */
function wp11e2r_child(mixed $socket, string $level, Closure $work): never
{
    $inherited = array_map(fn ($connection): array => [$connection->getRawPdo(), $connection->getRawReadPdo()], DB::getConnections());
    $result = ['value' => null, 'error' => 'the child gave no answer'];
    try {
        config(['database.connections.wp11e2r_child' => [...config('database.connections.wp11e2r_first'), 'isolation_level' => strtolower($level)]]);
        DB::setDefaultConnection('wp11e2r_child');
        DB::statement("SET lock_timeout = '10s'");
        fwrite($socket, DB::scalar('SELECT pg_backend_pid()')."\n");
        $value = $work();
        $result = ['value' => is_scalar($value) || is_array($value) ? $value : null, 'error' => null];
    } catch (Throwable $e) {
        $result['error'] = match (true) {
            property_exists($e, 'problem') && is_string($e->problem) => $e->problem,
            $e instanceof StaleWrite => StaleWrite::CODE,
            default => $e::class.': '.$e->getMessage(),
        };
    } finally {
        fwrite($socket, json_encode($result, JSON_THROW_ON_ERROR));
        fflush($socket);
        posix_kill(posix_getpid(), SIGKILL);
    }
    exit(1); // not reached
}

/** @return array<string, string> role by doctor id, of the seats in use */
function wp11e2r_seats(DutyShift $shift): array
{
    return wp11e2r_on(fn (): array => DB::table('duty_shift_members')->where('duty_shift_id', $shift->id)->whereNull('checked_out_at')->orderBy('doctor_id')->pluck('role', 'doctor_id')->all());
}

/** @return array<string, string> what the seats should be: one supervisor and these duty doctors */
function wp11e2r_want(Doctor $boss, Doctor ...$duty): array
{
    $want = [$boss->id => 'supervisor'];
    foreach ($duty as $doctor) {
        $want[$doctor->id] = 'duty_doctor';
    }
    ksort($want, SORT_STRING);

    return $want;
}

function wp11e2r_status(DutyShiftSwapRequest $request): string
{
    return wp11e2r_on(fn (): string => $request->refresh()->status);
}

/** Runs $work at this moment; the clock of the child is its own. */
function wp11e2r_at(string $time, Closure $work): Closure
{
    return function () use ($time, $work): mixed {
        test()->clock->set($time);

        return $work();
    };
}

function wp11e2r_version(DutyShift $shift): string
{
    return (string) wp11e2r_on(fn (): string => RosterFixtures::version($shift));
}

/** What a suspension and an ended registration do (decision 23): the doctors row first, then the calendar. */
function wp11e2r_stop(Doctor $doctor, string $how): void
{
    DB::transaction(function () use ($doctor, $how): void {
        DB::update('UPDATE doctors SET updated_at = updated_at WHERE id = ?::uuid', [$doctor->id]);
        CalendarLock::take($doctor->id);
        $how === 'suspended'
            ? DB::table('doctors')->where('id', $doctor->id)->update(['status' => 'suspended', 'is_bookable' => false])
            : DB::table('doctor_credentials')->where('doctor_id', $doctor->id)->update(['expires_on' => '2027-01-16']);
    }, 3);
}

const WP11E2R_DONE = ['waited' => true, 'value' => null, 'error' => null];

function wp11e2r_refused(string $code): array
{
    return ['waited' => true, 'value' => null, 'error' => $code];
}

it('race 32: two deciders at once: one decision, one change of the seat', function (string $level, bool $firstApproves, bool $secondApproves): void {
    $request = ($this->request)();
    $decide = function (bool $approves, User $by) use ($request): void {
        $approves ? SwapFixtures::approve($by, $request) : SwapFixtures::decline($by, $request);
    };

    expect(wp11e2r_race($level, fn () => $decide($firstApproves, $this->ops), fn () => $decide($secondApproves, RosterFixtures::login($this->boss))))->toBe(wp11e2r_refused('swap_already_decided'))
        ->and(wp11e2r_status($request))->toBe($firstApproves ? 'approved' : 'declined')
        ->and(wp11e2r_seats($this->shift))->toBe(wp11e2r_want($this->boss, $firstApproves ? $this->other : $this->duty))
        ->and(wp11e2r_on(fn (): int => DB::table('audit_logs')->where('action', 'duty_swap.decided')->where('subject_id', $request->id)->count()))->toBe(1);
})->with(WP11E2R_LEVELS)->with(['yes and yes' => [true, true], 'no and yes' => [false, true], 'yes and no' => [true, false]]);

it('race 32: two deciders give one open seat to two colleagues: one gets it', function (string $level): void {
    [$request, $third] = wp11e2r_committed(fn (): array => [SwapFixtures::ask($this->shift, $this->duty), RosterFixtures::doctor(['DUT'], 'Third')]);

    expect(wp11e2r_race($level, fn () => SwapFixtures::approve($this->ops, $request, $this->other), fn () => SwapFixtures::approve($this->ops, $request, $third)))->toBe(wp11e2r_refused('swap_already_decided'))
        ->and(wp11e2r_seats($this->shift))->toBe(wp11e2r_want($this->boss, $this->other));
})->with(WP11E2R_LEVELS);

it('race 33: an approval while operations take the doctor off: never two in the seat, never a swap of a seat that is gone', function (string $level, bool $removeFirst): void {
    $request = ($this->request)();
    $version = wp11e2r_version($this->shift);
    $seat = wp11e2r_on(fn () => RosterFixtures::seat($this->shift, $this->duty));
    $remove = function () use ($seat, $version): void {
        app(RemoveShiftMember::class)->handle($this->ops, $this->shift, $seat, $version, 'Ill');
    };
    $approve = fn () => SwapFixtures::approve($this->ops, $request);

    expect(wp11e2r_race($level, $removeFirst ? $remove : $approve, $removeFirst ? $approve : $remove))->toBe(wp11e2r_refused($removeFirst ? 'swap_already_decided' : StaleWrite::CODE))
        ->and(wp11e2r_status($request))->toBe($removeFirst ? 'closed' : 'approved')
        ->and(wp11e2r_on(fn (): ?string => $request->refresh()->decided_reason))->toBe($removeFirst ? 'seat removed' : 'Fits')
        ->and(wp11e2r_seats($this->shift))->toBe($removeFirst ? wp11e2r_want($this->boss) : wp11e2r_want($this->boss, $this->other));
})->with(WP11E2R_LEVELS)->with(['taken off first' => true, 'the approval first' => false]);

it('an approval while the shift is cancelled: one of the two', function (string $level, bool $cancelFirst): void {
    $request = ($this->request)();
    $version = wp11e2r_version($this->shift);
    $cancel = function () use ($version): void {
        app(CancelShift::class)->handle($this->ops, $this->shift, $version, 'Not needed');
    };
    $approve = fn () => SwapFixtures::approve($this->ops, $request);

    expect(wp11e2r_race($level, $cancelFirst ? $cancel : $approve, $cancelFirst ? $approve : $cancel))->toBe(wp11e2r_refused($cancelFirst ? 'shift_cancelled' : StaleWrite::CODE))
        ->and(wp11e2r_status($request))->toBe($cancelFirst ? 'closed' : 'approved')
        ->and(wp11e2r_seats($this->shift))->toBe(wp11e2r_want($this->boss, $cancelFirst ? $this->duty : $this->other));
})->with(WP11E2R_LEVELS)->with(['the cancel first' => true, 'the approval first' => false]);

it('race 34: an approval in the last second against the tick of the start: approved before it, or expired', function (string $level, bool $tickFirst): void {
    $request = ($this->request)();
    $tick = wp11e2r_at('2027-01-17 02:00:00', fn (): int => app(TickShifts::class)->handle());
    // The decider pressed in the last second; the answer to them is the clock when the lock is theirs.
    $approve = wp11e2r_at($tickFirst ? '2027-01-17 02:00:00' : '2027-01-17 01:59:59', fn () => SwapFixtures::approve($this->ops, $request));

    expect(wp11e2r_race($level, $tickFirst ? $tick : $approve, $tickFirst ? $approve : $tick))->toBe($tickFirst ? wp11e2r_refused('shift_started') : ['waited' => true, 'value' => 1, 'error' => null])
        ->and(wp11e2r_status($request))->toBe($tickFirst ? 'expired' : 'approved')
        ->and(wp11e2r_seats($this->shift))->toBe(wp11e2r_want($this->boss, $tickFirst ? $this->duty : $this->other));
})->with(WP11E2R_LEVELS)->with(['the tick first' => true, 'the approval first' => false]);

it('race 36: new times against an approval: nobody is put on hours the decider did not see, and nothing is on sale inside the shift', function (string $level, bool $saveFirst): void {
    $request = wp11e2r_committed(function (): DutyShiftSwapRequest {
        CalendarFixtures::everyDay($this->other->id, '09:00', '11:00');
        CalendarFixtures::everyDay($this->other->id, '13:00', '15:00');
        app(ReconcileSlots::class)->handle($this->other->id);

        return SwapFixtures::ask($this->shift, $this->duty);
    });
    $version = wp11e2r_version($this->shift);
    $save = function () use ($version): void {
        app(SaveShift::class)->handle($this->ops, $this->shift, ShiftKind::InstantGp, null, DhakaTime::fromDhaka('2027-01-17 12:00'), DhakaTime::fromDhaka('2027-01-17 16:00'), $version, 'Later');
    };
    $approve = fn () => SwapFixtures::approve($this->ops, $request, $this->other);

    expect(wp11e2r_race($level, $saveFirst ? $save : $approve, function () use ($saveFirst, $save, $approve): void {
        $saveFirst ? $approve() : $save();
    }))->toBe(wp11e2r_refused(StaleWrite::CODE))
        ->and(wp11e2r_status($request))->toBe($saveFirst ? 'open' : 'approved')
        ->and(wp11e2r_seats($this->shift))->toBe(wp11e2r_want($this->boss, $saveFirst ? $this->duty : $this->other))
        // Saved first: they are on no shift and keep the whole day. Approved first: 8 to 12 stays and the afternoon is theirs.
        ->and(wp11e2r_on(fn (): array => CalendarFixtures::starts($this->other->id, '2027-01-17')))->toBe([...($saveFirst ? ['09:00', '09:30', '10:00', '10:30'] : []), '13:00', '13:30', '14:00', '14:30']);
})->with(WP11E2R_LEVELS)->with(['the times first' => true, 'the approval first' => false]);

it('new times while an approval uses the yes for the old ones: the colleague is asked again', function (string $level): void {
    $request = ($this->request)();
    $version = wp11e2r_version($this->shift);

    expect(wp11e2r_race($level,
        fn () => app(SaveShift::class)->handle($this->ops, $this->shift, ShiftKind::InstantGp, null, DhakaTime::fromDhaka('2027-01-17 20:00'), DhakaTime::fromDhaka('2027-01-18 04:00'), $version, 'Night'),
        fn () => SwapFixtures::approve($this->ops, $request)))->toBe(wp11e2r_refused(StaleWrite::CODE))
        ->and(wp11e2r_on(fn (): array => $request->refresh()->only(['status', 'colleague_answer'])))->toBe(['status' => 'open', 'colleague_answer' => 'waiting'])
        ->and(wp11e2r_seats($this->shift))->toBe(wp11e2r_want($this->boss, $this->duty));
})->with(WP11E2R_LEVELS);

it('new times while the colleague says yes: no yes stands for hours nobody showed them', function (string $level, bool $saveFirst): void {
    $request = wp11e2r_committed(fn (): DutyShiftSwapRequest => SwapFixtures::ask($this->shift, $this->duty, $this->other));
    $version = wp11e2r_version($this->shift);
    $page = wp11e2r_on(fn (): string => SwapFixtures::version($request));
    $save = function () use ($version): void {
        app(SaveShift::class)->handle($this->ops, $this->shift, ShiftKind::InstantGp, null, DhakaTime::fromDhaka('2027-01-17 20:00'), DhakaTime::fromDhaka('2027-01-18 04:00'), $version, 'Night');
    };
    $yes = function () use ($request, $page): void {
        app(AnswerShiftSwap::class)->handle(RosterFixtures::login($this->other), SwapFixtures::read($request), true, $page);
    };

    expect(wp11e2r_race($level, $saveFirst ? $save : $yes, $saveFirst ? $yes : $save))->toBe($saveFirst ? wp11e2r_refused(StaleWrite::CODE) : WP11E2R_DONE)
        ->and(wp11e2r_on(fn (): array => $request->refresh()->only(['status', 'colleague_answer'])))->toBe(['status' => 'open', 'colleague_answer' => 'waiting']);
})->with(WP11E2R_LEVELS)->with(['the times first' => true, 'the yes first' => false]);

it('a yes and a no from two tabs: the first one counts', function (string $level, bool $yesFirst): void {
    $request = wp11e2r_committed(fn (): DutyShiftSwapRequest => SwapFixtures::ask($this->shift, $this->duty, $this->other));
    $page = wp11e2r_on(fn (): string => SwapFixtures::version($request));
    $say = function (bool $yes) use ($request, $page): void {
        app(AnswerShiftSwap::class)->handle(RosterFixtures::login($this->other), SwapFixtures::read($request), $yes, $page);
    };

    expect(wp11e2r_race($level, fn () => $say($yesFirst), fn () => $say(! $yesFirst)))->toBe(wp11e2r_refused('swap_already_answered'))
        ->and(wp11e2r_on(fn (): array => $request->refresh()->only(['status', 'colleague_answer'])))->toBe($yesFirst
            ? ['status' => 'open', 'colleague_answer' => 'accepted']
            : ['status' => 'colleague_declined', 'colleague_answer' => 'declined']);
})->with(WP11E2R_LEVELS)->with(['yes first' => true, 'no first' => false]);

it('the one who asked takes it back while it is approved: one of the two', function (string $level, bool $backFirst): void {
    $request = ($this->request)();
    $back = function () use ($request): void {
        app(WithdrawShiftSwap::class)->handle(RosterFixtures::login($this->duty), SwapFixtures::read($request));
    };
    $approve = fn () => SwapFixtures::approve($this->ops, $request);

    expect(wp11e2r_race($level, $backFirst ? $back : $approve, $backFirst ? $approve : $back))->toBe(wp11e2r_refused('swap_already_decided'))
        ->and(wp11e2r_status($request))->toBe($backFirst ? 'withdrawn' : 'approved')
        ->and(wp11e2r_seats($this->shift))->toBe(wp11e2r_want($this->boss, $backFirst ? $this->duty : $this->other));
})->with(WP11E2R_LEVELS)->with(['taken back first' => true, 'the approval first' => false]);

it('the colleague is stopped while the seat is given to them: refused, or stopped with the seat', function (string $level, string $how, bool $stopFirst): void {
    $request = ($this->request)();
    $stop = fn () => wp11e2r_stop($this->other, $how);
    $approve = fn () => SwapFixtures::approve($this->ops, $request);

    expect(wp11e2r_race($level, $stopFirst ? $stop : $approve, $stopFirst ? $approve : $stop))->toBe($stopFirst ? wp11e2r_refused($how === 'suspended' ? 'not_approved' : 'credentials_end') : WP11E2R_DONE)
        ->and(wp11e2r_status($request))->toBe($stopFirst ? 'open' : 'approved')
        ->and(wp11e2r_seats($this->shift))->toBe(wp11e2r_want($this->boss, $stopFirst ? $this->duty : $this->other));
})->with(WP11E2R_LEVELS)->with(['suspended', 'expired'])->with(['stopped first' => true, 'the approval first' => false]);

it('two swaps cross, A to B and B to A: both go through and nothing locks up', function (string $level): void {
    $there = ($this->request)();
    [$second, $back] = wp11e2r_committed(function (): array {
        $second = RosterFixtures::live($this->boss, [$this->other], '2027-01-17 13:00', '2027-01-17 17:00');

        return [$second, SwapFixtures::accepted($second, $this->other, $this->duty)];
    });

    expect(wp11e2r_race($level, fn () => SwapFixtures::approve($this->ops, $there), fn () => SwapFixtures::approve($this->ops, $back)))->toBe(WP11E2R_DONE)
        ->and(wp11e2r_seats($this->shift))->toBe(wp11e2r_want($this->boss, $this->other))
        ->and(wp11e2r_seats($second))->toBe(wp11e2r_want($this->boss, $this->duty));
})->with(WP11E2R_LEVELS);

it('one colleague gets a seat in two overlapping shifts at once: only one', function (string $level): void {
    $here = ($this->request)();
    [$second, $there] = wp11e2r_committed(function (): array {
        $giver = RosterFixtures::doctor(['DUT'], 'Giver');
        $second = RosterFixtures::live(RosterFixtures::doctor(['SUP']), [$giver], '2027-01-17 10:00', '2027-01-17 14:00');

        return [$second, SwapFixtures::accepted($second, $giver, $this->other)];
    });

    expect(wp11e2r_race($level, fn () => SwapFixtures::approve($this->ops, $here), fn () => SwapFixtures::approve($this->ops, $there)))->toBe(wp11e2r_refused('shift_overlap'))
        ->and(array_key_exists($this->other->id, wp11e2r_seats($second)))->toBeFalse()
        ->and(wp11e2r_status($there))->toBe('open');
})->with(WP11E2R_LEVELS);

it('two requests for one seat at once: one is open', function (string $level): void {
    $ask = fn () => SwapFixtures::ask($this->shift, $this->duty);

    expect(wp11e2r_race($level, $ask, $ask))->toBe(wp11e2r_refused('swap_open'))
        ->and(wp11e2r_on(fn (): int => DutyShiftSwapRequest::query()->where('duty_shift_id', $this->shift->id)->count()))->toBe(1);
})->with(WP11E2R_LEVELS);

it('a supervisor is replaced while they decide: they decide nothing any more', function (string $level): void {
    $request = ($this->request)();
    $new = wp11e2r_committed(fn (): Doctor => RosterFixtures::doctor(['SUP'], 'New boss'));
    $version = wp11e2r_version($this->shift);
    $answer = wp11e2r_race($level,
        fn () => app(AddShiftMember::class)->handle($this->ops, $this->shift, $new->id, MemberRole::Supervisor, $version, 'Ill'),
        fn () => SwapFixtures::approve(RosterFixtures::login($this->boss), $request));

    expect($answer['waited'])->toBeTrue()
        ->and($answer['error'])->toContain('AuthorizationException')
        ->and(wp11e2r_status($request))->toBe('open')
        ->and(wp11e2r_seats($this->shift))->toBe(wp11e2r_want($new, $this->duty));
})->with(WP11E2R_LEVELS);
