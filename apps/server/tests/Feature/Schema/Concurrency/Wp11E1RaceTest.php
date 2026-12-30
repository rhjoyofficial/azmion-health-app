<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Http\StaleWrite;
use App\Core\Time\DhakaTime;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Doctors\Actions\Review\TakeWorkAway;
use App\Modules\Doctors\Actions\Roster\AddShiftMember;
use App\Modules\Doctors\Actions\Roster\CopyRosterWeek;
use App\Modules\Doctors\Actions\Roster\PublishShift;
use App\Modules\Doctors\Actions\Roster\RemoveShiftMember;
use App\Modules\Doctors\Actions\Roster\SaveShift;
use App\Modules\Doctors\Actions\Roster\SetDoctorDutyRoles;
use App\Modules\Doctors\Actions\Roster\SetDutyStatus;
use App\Modules\Doctors\Actions\Roster\TickShifts;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Support\DoctorsOnDuty;
use App\Modules\Doctors\Support\DutyAvailabilityPort;
use App\Modules\Foundation\Models\UserRole;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CalendarFixtures;
use Tests\Support\RaceDoctors;
use Tests\Support\ReviewFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\SwapFixtures;

/*
 * The races of the duty roster (plan-WP-11, Proof, numbers 8 to 12, 17, 18, 21 to 26, and two of our own) with the REAL
 * Actions of group E1, on two connections that commit, at READ COMMITTED and at REPEATABLE READ.
 *
 * The order is fixed without a clock: FIRST writes on the parent's connection and leaves it uncommitted, SECOND runs in a
 * forked child until the server says that it waits for a lock, then FIRST commits. SECOND owns its transaction and its
 * retry, as in the application, so at both levels it must reach the end state of the test by itself.
 *
 * Who may act is not under test: every key and a fresh second step are given. The roles of the doctors are real rows.
 * What stands in for the Actions of group B is wp11e1r_stop(): the doctors row first, the seats after it (decision 23).
 */

const WP11E1R_LEVELS = ['READ COMMITTED', 'REPEATABLE READ'];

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
    foreach (['wp11e1r_first', 'wp11e1r_look'] as $name) {
        config(["database.connections.{$name}" => config("database.connections.{$default}")]);
        DB::purge($name);
    }
    $this->definitions = wp11e1r_committed(function (): bool {
        $missing = DB::table('setting_definitions')->doesntExist();
        if ($missing) {
            (new SettingDefinitionSeeder)->run();
        }

        return $missing;
    });
    [$this->ops, $this->boss, $this->duty, $this->shift] = wp11e1r_committed(function (): array {
        $boss = RosterFixtures::doctor(['SUP'], 'Boss');
        $duty = RosterFixtures::doctor(['DUT'], 'Duty');

        return [User::factory()->kind('staff')->create(), $boss, $duty, RosterFixtures::live($boss, [$duty])];
    });
});

afterEach(function (): void {
    DB::connection('wp11e1r_first')->rollBack(0);
    $pdo = DB::connection('wp11e1r_first')->getPdo();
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
    $pdo->prepare('DELETE FROM user_two_factor WHERE user_id >= ?::uuid')->execute([$this->marker]);
    if ($this->definitions) {
        $pdo->exec('DELETE FROM setting_definitions');
    }
    DB::purge('wp11e1r_first');
    DB::purge('wp11e1r_look');
});

/** Runs $work with the parent's race connection as the default one. */
function wp11e1r_on(Closure $work): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('wp11e1r_first');
    try {
        return $work();
    } finally {
        DB::setDefaultConnection($default);
    }
}

function wp11e1r_committed(Closure $work): mixed
{
    return wp11e1r_on(fn (): mixed => DB::transaction($work));
}

/**
 * $first stays uncommitted until $second, in its own process, waits for it (or has ended).
 *
 * @return array{waited: bool, value: mixed, error: string|null}
 */
function wp11e1r_race(string $level, Closure $first, Closure $second): array
{
    $one = DB::connection('wp11e1r_first');
    $one->beginTransaction();
    $one->statement("SET TRANSACTION ISOLATION LEVEL {$level}");
    wp11e1r_on($first);

    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP) ?: throw new RuntimeException('no socket pair');
    $pid = pcntl_fork();
    if ($pid === 0) {
        wp11e1r_child($pair[1], $level, $second);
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
        if ($waited = (bool) DB::connection('wp11e1r_look')->scalar('SELECT cardinality(pg_blocking_pids(?)) > 0', [$backend])) {
            break;
        }
        usleep(2_000);
    }

    wp11e1r_on(fn () => $one->commit());
    stream_set_blocking($socket, true);
    $answer .= (string) stream_get_contents($socket);
    fclose($socket);
    pcntl_waitpid($pid, $status);

    return ['waited' => $waited, ...json_decode($answer, true, flags: JSON_THROW_ON_ERROR)];
}

/** The child side; ends with SIGKILL, so no inherited connection is closed under the parent. */
function wp11e1r_child(mixed $socket, string $level, Closure $work): never
{
    $inherited = array_map(fn ($connection): array => [$connection->getRawPdo(), $connection->getRawReadPdo()], DB::getConnections());
    $result = ['value' => null, 'error' => 'the child gave no answer'];
    try {
        config(['database.connections.wp11e1r_child' => [...config('database.connections.wp11e1r_first'), 'isolation_level' => strtolower($level)]]);
        DB::setDefaultConnection('wp11e1r_child');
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

function wp11e1r_version(DutyShift $shift): string
{
    return (string) wp11e1r_on(fn (): string => RosterFixtures::version($shift));
}

function wp11e1r_seat(DutyShift $shift, Doctor $doctor): ?DutyShiftMember
{
    return wp11e1r_on(fn (): ?DutyShiftMember => RosterFixtures::seat($shift, $doctor));
}

/** What a suspension, an ended registration and "left" do to somebody on duty: the doctors row, then the seats. */
function wp11e1r_stop(Doctor $doctor, string $how): void
{
    DB::transaction(function () use ($doctor, $how): void {
        match ($how) {
            'suspended' => DB::table('doctors')->where('id', $doctor->id)->update(['status' => 'suspended', 'is_bookable' => false]),
            'expired' => [
                DB::update('UPDATE doctors SET updated_at = updated_at WHERE id = ?::uuid', [$doctor->id]),
                DB::table('doctor_credentials')->where('doctor_id', $doctor->id)->update(['expires_on' => '2027-01-16']),
            ],
            'left' => DB::table('doctors')->where('id', $doctor->id)->update(['status' => 'left', 'is_bookable' => false]),
        };
        DB::table('duty_shift_members')->where('doctor_id', $doctor->id)->where('availability', '<>', 'off')->update(['availability' => 'off']);
    }, 3);
}

function wp11e1r_switch(Doctor $doctor, DutyAvailability $to): string
{
    return app(SetDutyStatus::class)->handle(RosterFixtures::login($doctor), $to)->availability;
}

it('races 8 and 9: a patient takes a time while the shift over it is published', function (string $level, bool $patientFirst): void {
    [$draft, $slot] = wp11e1r_committed(function (): array {
        CalendarFixtures::everyDay($this->duty->id, '09:00', '11:00');
        app(ReconcileSlots::class)->handle($this->duty->id);

        return [RosterFixtures::draft($this->boss, [$this->duty], '2027-01-19 08:00', '2027-01-19 12:00'), CalendarFixtures::slotAt($this->duty->id, '2027-01-19 09:30')];
    });
    $version = wp11e1r_version($draft);
    $publish = function () use ($draft, $version): string {
        app(PublishShift::class)->handle($this->ops, $draft, true, $version, 'Ready');

        return 'published';
    };
    $hold = fn (): int => CalendarFixtures::hold($slot);
    $answer = wp11e1r_race($level, $patientFirst ? $hold : $publish, $patientFirst ? $publish : $hold);

    if ($patientFirst) {
        expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'slot_clash']);
    } elseif ($level === 'READ COMMITTED') {
        expect($answer)->toBe(['waited' => true, 'value' => 0, 'error' => null]);
    } else {
        expect($answer['error'])->toContain('40001'); // the bare statement of a patient has no retry of its own here
    }
    expect(wp11e1r_on(fn (): array => CalendarFixtures::state($slot)))->toBe($patientFirst ? ['held', 'open'] : ['void', 'void'])
        ->and(wp11e1r_on(fn (): bool => $draft->refresh()->isLive()))->toBe(! $patientFirst);
})->with(WP11E1R_LEVELS)->with(['the patient first' => true, 'the publish first' => false]);

it('race 10: one doctor is put on two overlapping shifts: one is refused', function (string $level): void {
    [$a, $b, $doctor] = wp11e1r_committed(fn (): array => [
        RosterFixtures::live(RosterFixtures::doctor(['SUP']), [], '2027-01-20 08:00', '2027-01-20 12:00'),
        RosterFixtures::draft(null, [], '2027-01-20 11:00', '2027-01-20 15:00'),
        RosterFixtures::doctor(['DUT'], 'Wanted'),
    ]);
    $add = function (DutyShift $shift, string $version) use ($doctor): void {
        app(AddShiftMember::class)->handle($this->ops, $shift, $doctor->id, MemberRole::DutyDoctor, $version, 'Plan');
    };
    [$va, $vb] = [wp11e1r_version($a), wp11e1r_version($b)];

    expect(wp11e1r_race($level, fn () => $add($a, $va), fn () => $add($b, $vb)))->toBe(['waited' => true, 'value' => null, 'error' => 'shift_overlap'])
        ->and(wp11e1r_seat($a, $doctor))->not->toBeNull()
        ->and(wp11e1r_seat($b, $doctor))->toBeNull();
})->with(WP11E1R_LEVELS);

it('race 11: two planners change the supervisor from one page: one supervisor at the end', function (string $level): void {
    [$one, $two] = wp11e1r_committed(fn (): array => [RosterFixtures::doctor(['SUP'], 'One'), RosterFixtures::doctor(['SUP'], 'Two')]);
    $version = wp11e1r_version($this->shift);
    $replace = function (Doctor $by) use ($version): void {
        app(AddShiftMember::class)->handle($this->ops, $this->shift, $by->id, MemberRole::Supervisor, $version, 'Ill');
    };

    expect(wp11e1r_race($level, fn () => $replace($one), fn () => $replace($two)))->toBe(['waited' => true, 'value' => null, 'error' => StaleWrite::CODE])
        ->and(wp11e1r_on(fn (): array => $this->shift->members()->where('role', 'supervisor')->pluck('doctor_id')->all()))->toBe([$one->id]);
})->with(WP11E1R_LEVELS);

it('race 12: a doctor goes off while the queue makes an offer: never offered after going off, no switch lost', function (string $level, bool $offFirst): void {
    $this->clock->set('2027-01-17 03:00:00');
    wp11e1r_committed(fn (): string => wp11e1r_switch($this->duty, DutyAvailability::Available));
    // WP-12's offer: lock the seat, pass by a locked one, then busy.
    $offer = fn (): ?string => DB::transaction(function (): ?string {
        $seat = app(DoctorsOnDuty::class)->query(ShiftKind::InstantGp)->lock('FOR UPDATE OF m SKIP LOCKED')->first(['m.id']);

        return $seat !== null && app(DutyAvailabilityPort::class)->markBusy($seat->id) ? $seat->id : null;
    }, 3);
    $off = fn (): string => wp11e1r_switch($this->duty, DutyAvailability::Off);
    $answer = wp11e1r_race($level, $offFirst ? $off : $offer, $offFirst ? $offer : $off);

    expect($answer)->toBe($offFirst ? ['waited' => false, 'value' => null, 'error' => null] : ['waited' => true, 'value' => null, 'error' => 'in_consult'])
        ->and(wp11e1r_seat($this->shift, $this->duty)->availability)->toBe($offFirst ? 'off' : 'busy');
})->with(WP11E1R_LEVELS)->with(['off first' => true, 'the offer first' => false]);

it('races 17, 21 and 22: a doctor is stopped while going on duty: never on duty at the end', function (string $level, bool $stopFirst, string $how): void {
    $this->clock->set('2027-01-17 03:00:00');
    $stop = fn () => wp11e1r_stop($this->duty, $how);
    $on = fn (): string => wp11e1r_switch($this->duty, DutyAvailability::Available);
    $answer = wp11e1r_race($level, $stopFirst ? $stop : $on, $stopFirst ? $on : $stop);

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => $stopFirst ? 'duty_not_allowed' : null])
        ->and(wp11e1r_seat($this->shift, $this->duty)->availability)->toBe('off')
        ->and(wp11e1r_on(fn (): array => app(DoctorsOnDuty::class)->now(ShiftKind::InstantGp)))->toBe([]);
})->with(WP11E1R_LEVELS)->with(['the stop first' => true, 'the switch first' => false])->with(['suspended', 'expired', 'left']);

it('race 18: the shift closes while a doctor switches: the seat ends off', function (string $level, bool $closeFirst): void {
    $at = function (string $time, Closure $work): Closure {
        return function () use ($time, $work): mixed {
            $this->clock->set($time);

            return $work();
        };
    };
    // The doctor pressed in the last second of the shift.
    $on = $at('2027-01-17 05:59:59', fn (): string => wp11e1r_switch($this->duty, DutyAvailability::Available));
    $close = $at('2027-01-17 06:00:00', fn (): int => app(TickShifts::class)->handle());
    $answer = wp11e1r_race($level, $closeFirst ? $close : $on, $closeFirst ? $on : $close);

    expect($answer)->toBe($closeFirst ? ['waited' => true, 'value' => null, 'error' => 'not_on_shift'] : ['waited' => true, 'value' => 1, 'error' => null])
        ->and(wp11e1r_on(fn (): string => $this->shift->refresh()->status))->toBe('closed')
        ->and(wp11e1r_seat($this->shift, $this->duty)->availability)->toBe('off');
})->with(WP11E1R_LEVELS)->with(['the close first' => true, 'the switch first' => false]);

it('race 23: new times on a draft against its publish: no deadlock, and the second works from an old page', function (string $level, bool $publishFirst): void {
    $draft = wp11e1r_committed(function (): DutyShift {
        CalendarFixtures::everyDay($this->duty->id, '09:00', '11:00');
        app(ReconcileSlots::class)->handle($this->duty->id);

        return RosterFixtures::draft($this->boss, [$this->duty], '2027-01-19 08:00', '2027-01-19 10:00');
    });
    $version = wp11e1r_version($draft);
    $publish = function () use ($draft, $version): void {
        app(PublishShift::class)->handle($this->ops, $draft, true, $version, 'Ready');
    };
    $save = function () use ($draft, $version): void {
        app(SaveShift::class)->handle($this->ops, $draft, ShiftKind::InstantGp, null, DhakaTime::fromDhaka('2027-01-19 10:00'), DhakaTime::fromDhaka('2027-01-19 12:00'), $version, 'Later');
    };

    expect(wp11e1r_race($level, $publishFirst ? $publish : $save, $publishFirst ? $save : $publish))->toBe(['waited' => true, 'value' => null, 'error' => StaleWrite::CODE])
        ->and(wp11e1r_on(fn (): bool => $draft->refresh()->isLive()))->toBe($publishFirst)
        ->and(wp11e1r_on(fn (): array => CalendarFixtures::starts($this->duty->id, '2027-01-19')))->toBe($publishFirst ? ['10:00', '10:30'] : ['09:00', '09:30', '10:00', '10:30']);
})->with(WP11E1R_LEVELS)->with(['the publish first' => true, 'the save first' => false]);

it('race 24: a duty role is taken while the doctor gets a seat: never a seat without the role', function (string $level, bool $revokeFirst): void {
    $doctor = wp11e1r_committed(fn (): Doctor => RosterFixtures::doctor(['DUT'], 'Wanted'));
    $version = wp11e1r_version($this->shift);
    $page = wp11e1r_on(fn (): string => SetDoctorDutyRoles::version($doctor->user_id));
    $revoke = function () use ($doctor, $page): void {
        app(SetDoctorDutyRoles::class)->handle($this->ops, $doctor, [], $page, 'Leaves the team');
    };
    $add = function () use ($doctor, $version): void {
        app(AddShiftMember::class)->handle($this->ops, $this->shift, $doctor->id, MemberRole::DutyDoctor, $version, 'Plan');
    };

    expect(wp11e1r_race($level, $revokeFirst ? $revoke : $add, $revokeFirst ? $add : $revoke))->toBe(['waited' => true, 'value' => null, 'error' => $revokeFirst ? 'role_missing' : 'on_live_shift'])
        ->and(wp11e1r_seat($this->shift, $doctor) !== null)->toBe(! $revokeFirst)
        ->and(wp11e1r_on(fn (): array => array_values(SetDoctorDutyRoles::held($doctor->user_id))))->toBe($revokeFirst ? [] : ['DUT']);
})->with(WP11E1R_LEVELS)->with(['the role first' => true, 'the seat first' => false]);

it('race 25: a duty role is taken while the doctor goes on duty: not on duty without the role', function (string $level): void {
    $this->clock->set('2027-01-17 03:00:00');
    $page = wp11e1r_on(fn (): string => SetDoctorDutyRoles::version($this->duty->user_id));
    $answer = wp11e1r_race($level,
        fn (): string => wp11e1r_switch($this->duty, DutyAvailability::Available),
        fn () => app(SetDoctorDutyRoles::class)->handle($this->ops, $this->duty, [], $page, 'Leaves the team'));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'on_live_shift'])
        ->and(wp11e1r_seat($this->shift, $this->duty)->availability)->toBe('available')
        ->and(wp11e1r_on(fn (): array => array_values(SetDoctorDutyRoles::held($this->duty->user_id))))->toBe(['DUT']);
})->with(WP11E1R_LEVELS);

it('race 26: two saves of the duty roles from one page: the second is stale', function (string $level): void {
    $doctor = wp11e1r_committed(fn (): Doctor => RosterFixtures::doctor([], 'New'));
    $page = wp11e1r_on(fn (): string => SetDoctorDutyRoles::version($doctor->user_id));
    $save = fn (string $role) => app(SetDoctorDutyRoles::class)->handle($this->ops, $doctor, [$role], $page, 'Joins');

    expect(wp11e1r_race($level, fn () => $save('DUT'), fn () => $save('SUP')))->toBe(['waited' => true, 'value' => null, 'error' => StaleWrite::CODE])
        ->and(wp11e1r_on(fn (): array => array_values(SetDoctorDutyRoles::held($doctor->user_id))))->toBe(['DUT']);
})->with(WP11E1R_LEVELS);

it('a doctor is taken off the shift while going on duty: the seat is gone or ended, and off', function (string $level, bool $removeFirst): void {
    $this->clock->set('2027-01-17 03:00:00');
    $version = wp11e1r_version($this->shift);
    $seat = wp11e1r_seat($this->shift, $this->duty);
    $remove = function () use ($seat, $version): void {
        app(RemoveShiftMember::class)->handle($this->ops, $this->shift, $seat, $version, 'Ill');
    };
    $on = fn (): string => wp11e1r_switch($this->duty, DutyAvailability::Available);
    $answer = wp11e1r_race($level, $removeFirst ? $remove : $on, $removeFirst ? $on : $remove);
    $left = wp11e1r_seat($this->shift, $this->duty);

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => $removeFirst ? 'not_on_shift' : null])
        ->and($left?->availability)->toBe($removeFirst ? null : 'off')
        ->and($left?->checked_out_at !== null)->toBe(! $removeFirst);
})->with(WP11E1R_LEVELS)->with(['taken off first' => true, 'the switch first' => false]);

it('the two last duty doctors of a shift go at the same moment: operations are told once', function (string $level, bool $takenOff): void {
    [$one, $other, $shift] = wp11e1r_committed(function (): array {
        UserRole::factory()->code('OPS')->create(['user_id' => $this->ops->id]);
        ReviewFixtures::templates('staff.duty_seat_empty');
        [$one, $other] = [RosterFixtures::doctor(['DUT'], 'One'), RosterFixtures::doctor(['DUT'], 'Other')];

        return [$one, $other, RosterFixtures::live($this->boss, [$one, $other], '2027-01-19 08:00', '2027-01-19 12:00')];
    });
    $version = wp11e1r_version($shift);
    $suspend = fn (Doctor $doctor) => DB::transaction(function () use ($doctor): void {
        DB::table('doctors')->where('id', $doctor->id)->update(['status' => 'suspended', 'is_bookable' => false]);
        app(TakeWorkAway::class)->handle($doctor->id, 'suspended', true);
    }, 3);
    $answer = wp11e1r_race($level, fn () => $suspend($one), fn () => $takenOff
        ? app(RemoveShiftMember::class)->handle(RosterFixtures::login($this->boss), $shift, RosterFixtures::seat($shift, $other), $version, 'Ill')
        : $suspend($other));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => null])
        ->and(wp11e1r_on(fn (): int => DB::table('notifications')->where('user_id', $this->ops->id)->where('template_key', 'staff.duty_seat_empty')->count()))->toBe(1);
})->with(WP11E1R_LEVELS)->with(['both suspended' => false, 'one suspended, one taken off by the supervisor' => true]);

it('a planner adds themselves while a colleague asks to give the seat up: the request is seen', function (string $level): void {
    $self = wp11e1r_committed(function (): Doctor {
        ReviewFixtures::templates('staff.shift_swap_waiting');
        $self = RosterFixtures::doctor(['DUT'], 'Planner');
        DB::update("UPDATE users SET phone_hash = sha256('one person'), phone_enc = 'x' WHERE id IN (?, ?)", [$this->ops->id, $self->user_id]);

        return $self;
    });
    $version = wp11e1r_version($this->shift);
    $answer = wp11e1r_race($level, fn () => SwapFixtures::ask($this->shift, $this->duty),
        fn () => app(AddShiftMember::class)->handle($this->ops, $this->shift, $self->id, MemberRole::DutyDoctor, $version, 'I step in'));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'own_record'])
        ->and(wp11e1r_seat($this->shift, $self))->toBeNull();
})->with(WP11E1R_LEVELS);

it('two copies of one week at the same time: every shift once', function (string $level): void {
    $copy = fn (): int => app(CopyRosterWeek::class)->handle($this->ops, '2027-01-11', '2027-01-18', 'Same again')['made'];

    expect(wp11e1r_race($level, $copy, $copy))->toBe(['waited' => true, 'value' => 0, 'error' => null])
        ->and(wp11e1r_on(fn (): int => DutyShift::query()->where('starts_at', '2027-01-24 02:00:00+00')->count()))->toBe(1);
})->with(WP11E1R_LEVELS);
