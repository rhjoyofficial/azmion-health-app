<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\SignInGates;
use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Http\RateLimits;
use App\Core\Notify\Sms\SmsBinding;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Actions\ConfirmPhoneChange;
use App\Modules\Accounts\Actions\FreezeFromLink;
use App\Modules\Accounts\Actions\StartPhoneChange;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\Actions\RevokeDeviceSession;
use App\Modules\Foundation\Jobs\DeliverCode;
use App\Modules\Foundation\Models\OtpCode;
use App\Modules\Foundation\SignIn\DeviceInfo;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\CodePurpose;
use App\Modules\Foundation\Support\OtpHasher;
use App\Modules\Foundation\Support\TicketKind;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;

/*
 * WP-07 verifier round 4, R4-M1 and R4-L5: the neighbours of the phone-move confirm that the round 3 race test left
 * out. Each of them holds one row and then writes a row that REFERENCES the user (a foreign-key check on the user
 * row), or touches the user row last; the confirm, "cancel" and the freeze link hold the user row first. With a user
 * row lock that also stops foreign-key checks, each pair below ends in a PostgreSQL deadlock (40P01), which the person
 * sees as HTTP 500.
 *
 * These are not left to chance. Every case is steered into the one order that closes the cycle, with a GATE: a third
 * connection that holds a lock the first runner needs in the middle of its work, so it stops while it holds what the
 * second runner will ask for. The parent waits until PostgreSQL itself reports the runners as waiting
 * (pg_stat_activity), then lets go of the gate. The real Actions run in forked children, each on its own connection,
 * with real commits (the PhoneMoveRaceTest pattern; own copies of the helpers, Pest helpers are global functions).
 *
 * What must hold: nobody is ended by a deadlock, and the end state is whole.
 * - a new move started while a confirm runs, in three shapes: the whole start with the code jobs run in the request
 *   (sync queue), one code job alone (a queue worker), and the start's own transaction alone (the jobs still queued);
 * - the last step of a sign-in on a known second device while the confirm from the first device runs;
 * - "cancel" against a new start, and the owner's freeze link against a new start;
 * - "sign out this device" (RevokeDeviceSession, another holder of a device row that then writes an `auth_events` row)
 *   while the confirm runs, which signs every other device out at its end;
 * - "cancel" while a confirm is finishing (R4-L6: cancel takes the account row first and reads the request under its
 *   lock, so it never writes "rejected" over a move that has just finished);
 * - a sign-up that takes the new number while the confirm runs (R4-L4: the move ends with 409 `number_taken`, as when
 *   the account was there before, never with the unique index as HTTP 500).
 *
 * Fixtures are committed through neighbour_race_a and removed at the end by their UUIDv7 key (audit rows by time,
 * tokens by owner).
 */

const NEIGHBOUR_RACE_CHILD = 'neighbour_race_child';

function neighbourRacePdo(string $name): PDO
{
    $default = config('database.default');
    config(["database.connections.{$name}" => config("database.connections.{$default}")]);
    DB::purge($name);
    $pdo = DB::connection($name)->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

/**
 * One forked child on its own connection at $isolation; it starts at once. Its answer: what $work returns when that is
 * a string, else 'ok'; the code of a refusal (CodeProblem, AuthProblem); or 'error: ...'.
 *
 * @param  Closure(): mixed  $work
 * @return array{pid: int, socket: resource}
 */
function neighbourRaceFork(string $isolation, Closure $work): array
{
    $config = config('database.connections.'.config('database.default'));
    $config['isolation_level'] = strtolower($isolation);
    config(['database.connections.'.NEIGHBOUR_RACE_CHILD => $config]);

    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($pair === false) {
        throw new RuntimeException('neighbourRaceFork: no socket pair');
    }
    $pid = pcntl_fork();
    if ($pid === -1) {
        throw new RuntimeException('neighbourRaceFork: fork failed');
    }
    if ($pid === 0) {
        fclose($pair[0]);
        neighbourRaceChild($pair[1], $work);
    }
    fclose($pair[1]);

    return ['pid' => $pid, 'socket' => $pair[0]];
}

/** The child side: never returns. Keeps every inherited PDO alive (closing one would end the parent's session). */
function neighbourRaceChild(mixed $socket, Closure $work): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $result = 'error: no result';
    try {
        DB::setDefaultConnection(NEIGHBOUR_RACE_CHILD);
        DB::connection(NEIGHBOUR_RACE_CHILD)->statement("SET lock_timeout = '15s'");
        try {
            $answer = $work();
            $result = is_string($answer) ? $answer : 'ok';
        } catch (CodeProblem $problem) {
            $result = $problem->problemCode;
        } catch (AuthProblem $problem) {
            $result = $problem->problem;
        } catch (Throwable $e) {
            $result = 'error: '.$e::class.': '.str_replace("\n", ' ', $e->getMessage());
        }
    } catch (Throwable $e) {
        $result = 'error: setup: '.$e->getMessage();
    } finally {
        fwrite($socket, $result);
        fflush($socket);
        posix_kill(posix_getpid(), SIGKILL);
    }
    exit(1); // not reached
}

/** Has the child written its answer? */
function neighbourRaceAnswered(array $child): bool
{
    $read = [$child['socket']];
    $write = null;
    $except = null;

    return stream_select($read, $write, $except, 0, 0) === 1;
}

function neighbourRaceAnswer(array $child): string
{
    $answer = trim((string) stream_get_contents($child['socket']));
    fclose($child['socket']);
    pcntl_waitpid($child['pid'], $status);

    return $answer;
}

/**
 * Waits until PostgreSQL reports $count sessions of this database as waiting for a lock ('waiting'), or until $child
 * has answered ('answered'). With $rowsOnly a session that waits for a table lock (the audit gate) is not counted.
 */
function neighbourRaceUntil(PDO $pdo, int $count, ?array $child = null, bool $rowsOnly = false): string
{
    $until = microtime(true) + 12;
    while (microtime(true) < $until) {
        if ($child !== null && neighbourRaceAnswered($child)) {
            return 'answered';
        }
        $waiting = (int) neighbourRaceValue($pdo, "SELECT count(*) FROM pg_stat_activity
            WHERE datname = current_database() AND pid <> pg_backend_pid() AND wait_event_type = 'Lock'".($rowsOnly ? " AND wait_event <> 'relation'" : ''));
        if ($waiting >= $count) {
            return 'waiting';
        }
        usleep(20_000);
    }

    throw new RuntimeException("neighbourRaceUntil: after 12 s fewer than {$count} sessions wait for a lock and nobody answered");
}

/**
 * @template T
 *
 * @param  Closure(): T  $make
 * @return T
 */
function neighbourRaceCommitted(Closure $make): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('neighbour_race_a');
    try {
        return DB::connection('neighbour_race_a')->transaction($make);
    } finally {
        DB::setDefaultConnection($default);
    }
}

function neighbourRaceValue(PDO $pdo, string $sql, array $params = []): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
}

function neighbourRaceCleanupSince(PDO $pdo, string $marker, string $since): void
{
    $pdo->exec("SET lock_timeout = '0'");
    $pdo->exec('SET session_replication_role = replica');
    $tables = $pdo->query("SELECT c.relname FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.atttypid = 'uuid'::regtype
        WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        $pdo->prepare("DELETE FROM \"{$table}\" WHERE id >= ?::uuid")->execute([$marker]);
    }
    // Audit ids come from the test clock and sort before the marker; tokens have bigint keys.
    $pdo->prepare('DELETE FROM audit_logs WHERE created_at >= ?::timestamptz')->execute([$since]);
    $pdo->exec('DELETE FROM personal_access_tokens p WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.id = p.tokenable_id)');
    $pdo->exec('SET session_replication_role = DEFAULT');
}

/** A live code row of $purpose for $phone, as DeliverCode writes it. @return array{0: string, 1: string} id, code */
function neighbourRaceCode(string $phone, string $purpose, Surface $surface): array
{
    $now = CarbonImmutable::now('UTC');
    $id = (string) Str::uuid7();
    $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
    OtpCode::query()->create(['id' => $id, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $phone), 'purpose' => $purpose,
        'audience' => $surface->audience(), 'code_hash' => app(OtpHasher::class)->hash($id, $code), 'attempts' => 0,
        'expires_at' => $now->addMinutes(5), 'created_at' => $now, 'updated_at' => $now]);

    return [$id, $code];
}

/**
 * A committed open move of the patient app, as StartPhoneChange leaves it: a patient on the old number, the pending
 * request, its `phone_change` ticket and one live code per number.
 *
 * @return array{user: string, request: string, ticket: string, old: string, new: string, oldCode: string, newCode: string,
 *     oldCodeId: string, newCodeId: string, oldHash: string, newHash: string}
 */
function neighbourRaceOpen(bool $twoStepOn = true): array
{
    return neighbourRaceCommitted(function () use ($twoStepOn): array {
        $old = '+88017'.random_int(10000000, 99999999);
        $new = '+88018'.random_int(10000000, 99999999);
        $oldHash = BlindIndex::of(BlindIndex::PHONE, $old);
        $newHash = BlindIndex::of(BlindIndex::PHONE, $new);
        $user = FactorsFixtures::user(['PAT'], twoStepOn: $twoStepOn);
        $user->forceFill(['phone_enc' => $old, 'phone_hash' => $oldHash])->save();

        $request = new PhoneChangeRequest;
        $request->forceFill(['user_id' => $user->id, 'old_phone_hash' => $oldHash, 'new_phone_hash' => $newHash,
            'method' => 'old_and_new_codes', 'status' => 'pending'])->save();
        $ticket = app(IssueTicket::class)->handle(TicketKind::PhoneChange, Surface::PatientApp, $oldHash, $user->account_kind, $user->id,
            state: ['request_id' => (string) $request->getKey(), 'new' => $new])->ticket;
        [$oldCodeId, $oldCode] = neighbourRaceCode($old, 'phone_change_old', Surface::PatientApp);
        [$newCodeId, $newCode] = neighbourRaceCode($new, 'phone_change_new', Surface::PatientApp);

        return ['user' => $user->id, 'request' => (string) $request->getKey(), 'ticket' => $ticket, 'old' => $old, 'new' => $new,
            'oldCode' => $oldCode, 'newCode' => $newCode, 'oldCodeId' => $oldCodeId, 'newCodeId' => $newCodeId,
            'oldHash' => Bytea::literal($oldHash), 'newHash' => Bytea::literal($newHash)];
    });
}

/** The right confirm of the move, as the API controller runs it. */
function neighbourRaceConfirm(array $move): void
{
    app(ConfirmPhoneChange::class)->handle(User::query()->findOrFail($move['user']), Surface::PatientApp, $move['ticket'], $move['request'],
        $move['oldCode'], $move['newCode'], null);
}

/** A new move of the same account to another number, as the API controller starts it. */
function neighbourRaceStart(array $move): void
{
    app(StartPhoneChange::class)->handle(User::query()->findOrFail($move['user']), Surface::PatientApp, '+88019'.random_int(10000000, 99999999), 'en');
}

/**
 * The confirm stopped in the middle: the gate holds the move's ticket row, so the confirm child holds the user row
 * (its first lock) and waits for the ticket (its second).
 *
 * @return array{pid: int, socket: resource} the confirm child
 */
function neighbourRaceConfirmHeldAtTicket(PDO $pdo, PDO $gate, array $move, string $isolation): array
{
    $gate->beginTransaction();
    $gate->prepare("SELECT id FROM auth_tickets WHERE user_id = ? AND kind = 'phone_change' FOR UPDATE")->execute([$move['user']]);
    $confirm = neighbourRaceFork($isolation, fn () => neighbourRaceConfirm($move));
    neighbourRaceUntil($pdo, 1);

    return $confirm;
}

/** Waits until a session of this database waits for a lock while it runs a statement that starts with $start. */
function neighbourRaceUntilStatement(PDO $pdo, string $start): void
{
    $until = microtime(true) + 12;
    while (microtime(true) < $until) {
        $waiting = (int) neighbourRaceValue($pdo, "SELECT count(*) FROM pg_stat_activity
            WHERE datname = current_database() AND pid <> pg_backend_pid() AND wait_event_type = 'Lock' AND query ILIKE ?", [$start.'%']);
        if ($waiting > 0) {
            return;
        }
        usleep(20_000);
    }

    throw new RuntimeException("neighbourRaceUntilStatement: after 12 s nobody waits in a statement that starts with {$start}");
}

/** @return array{moved: bool, request: string, note: ?string, pending: int, account: string, liveDevices: int, tokens: int} */
function neighbourRaceState(PDO $pdo, array $move): array
{
    $note = neighbourRaceValue($pdo, 'SELECT check_note FROM phone_change_requests WHERE id = ?', [$move['request']]);

    return [
        'moved' => (bool) neighbourRaceValue($pdo, 'SELECT phone_hash = ?::bytea FROM users WHERE id = ?', [$move['newHash'], $move['user']]),
        'request' => (string) neighbourRaceValue($pdo, 'SELECT status FROM phone_change_requests WHERE id = ?', [$move['request']]),
        'note' => is_string($note) ? $note : null,
        'pending' => (int) neighbourRaceValue($pdo, "SELECT count(*) FROM phone_change_requests WHERE user_id = ? AND status = 'pending'", [$move['user']]),
        'account' => (string) neighbourRaceValue($pdo, 'SELECT status FROM users WHERE id = ?', [$move['user']]),
        'liveDevices' => (int) neighbourRaceValue($pdo, 'SELECT count(*) FROM device_sessions WHERE user_id = ? AND revoked_at IS NULL', [$move['user']]),
        'tokens' => (int) neighbourRaceValue($pdo, 'SELECT count(*) FROM personal_access_tokens WHERE tokenable_id = ?', [$move['user']]),
    ];
}

beforeEach(function (): void {
    TestClock::install(CarbonImmutable::now('UTC')->startOfSecond()->format('Y-m-d H:i:s'));
    $this->pdo = neighbourRacePdo('neighbour_race_a');
    $this->gate = neighbourRacePdo('neighbour_race_gate');
    $this->secondGate = neighbourRacePdo('neighbour_race_gate_2');
    $this->marker = (string) Str::uuid7();
    $this->since = (string) neighbourRaceValue($this->pdo, 'SELECT clock_timestamp()');
    // The children read the settings on their own connections: the catalogue is committed for the test when none is,
    // and removed after RefreshDatabase's rollback has let go of the rows.
    if ((int) neighbourRaceValue($this->pdo, 'SELECT count(*) FROM setting_definitions') === 0) {
        neighbourRaceCommitted(fn () => (new SettingDefinitionSeeder)->run());
        $pdo = $this->pdo;
        $this->beforeApplicationDestroyed(fn () => $pdo->exec('DELETE FROM setting_definitions'));
    }
    // The start asks for codes: the test SMS sender (it writes the message log) and the limiters, as FlowsFixtures.
    SmsBinding::register(app());
    RateLimits::register();
    // Read once before the fork, so every child starts with the same cached values.
    $settings = app(SettingsService::class);
    foreach (['otp.max_attempts', 'otp.valid_minutes', 'auth.ticket_minutes', 'auth.ticket_max_minutes'] as $key) {
        $settings->int($key);
    }
});

afterEach(function (): void {
    foreach ([$this->gate, $this->secondGate, $this->pdo] as $pdo) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
    neighbourRaceCleanupSince($this->pdo, $this->marker, $this->since);
});

it('SignIn: a new phone move started while a confirm runs never deadlocks (R4-M1)', function (string $shape, string $isolation): void {
    $move = neighbourRaceOpen();
    $confirm = neighbourRaceConfirmHeldAtTicket($this->pdo, $this->gate, $move, $isolation);

    // The neighbour runs while the confirm holds the user row. Before round 4 it stopped at its first row that
    // references the user, holding a code row or the request row the confirm needs next.
    $neighbour = neighbourRaceFork($isolation, function () use ($shape, $move): void {
        if ($shape === 'the code job of a queue worker') {
            app()->call([new DeliverCode($move['old'], CodePurpose::PhoneChangeOld, Surface::PatientApp, 'en', $move['user']), 'handle']);

            return;
        }
        if ($shape === 'the start alone, its code jobs still queued') {
            Queue::fake();
        }
        neighbourRaceStart($move);
    });
    neighbourRaceUntil($this->pdo, 2, $neighbour);
    $this->gate->rollBack();

    $results = ['confirm' => neighbourRaceAnswer($confirm), 'neighbour' => neighbourRaceAnswer($neighbour)];
    $state = neighbourRaceState($this->pdo, $move);
    $seen = json_encode(['results' => $results, 'state' => $state]);

    expect($results['neighbour'])->toBe('ok', $seen)
        ->and($state['moved'])->toBeFalse($seen);
    if ($shape === 'the code job of a queue worker') {
        // The job replaced the old-number code: the confirm's old code is now a wrong one, counted on the new row.
        expect($results['confirm'])->toBe('code_invalid', $seen)
            ->and($state['request'])->toBe('pending', $seen)
            ->and((bool) neighbourRaceValue($this->pdo, 'SELECT consumed_at IS NOT NULL FROM otp_codes WHERE id = ?', [$move['oldCodeId']]))->toBeTrue($seen)
            ->and((int) neighbourRaceValue($this->pdo, "SELECT sum(attempts) FROM otp_codes WHERE phone_hash = ?::bytea AND purpose = 'phone_change_old' AND id <> ?",
                [$move['oldHash'], $move['oldCodeId']]))->toBe(1, $seen);
    } else {
        // The new move replaced the one being confirmed: its ticket finishes nothing, and no code is looked at.
        expect($results['confirm'])->toBe('ticket_invalid', $seen)
            ->and($state['request'])->toBe('rejected', $seen)
            ->and($state['note'])->toBe('replaced by a new request', $seen)
            ->and($state['pending'])->toBe(1, $seen);
    }
})->with([
    'the whole start, code jobs run in the request',
    'the code job of a queue worker',
    'the start alone, its code jobs still queued',
])->with(['READ COMMITTED', 'REPEATABLE READ']);

it('SignIn: the last step of a sign-in on a known second device while a confirm runs never deadlocks (R4-L5)', function (string $isolation): void {
    // Two-step off and a device known by its trust token: the code alone finishes the sign-in (decision 26).
    $move = neighbourRaceOpen(twoStepOn: false);
    [$trust, $code] = neighbourRaceCommitted(fn (): array => [
        FlowsFixtures::trustedDevice(User::query()->findOrFail($move['user']), 'patient_app'),
        neighbourRaceCode($move['old'], 'sign_in', Surface::PatientApp)[1],
    ]);
    // The consent gate belongs to another test: here the sign-up consent is current.
    app()->bind(SignInGates::class, fn (): SignInGates => new class implements SignInGates
    {
        public function consentIsCurrent(User $user): bool
        {
            return true;
        }

        public function mayRegister(string $phoneHash): bool
        {
            return true;
        }
    });
    $device = new DeviceInfo('patient_app', 'android', 'Dorodi app on Android', null, null, ['*' => $trust]);

    // The first gate stops every audit row. The sign-in writes one right after it took its device row, so it stops
    // there, holding that row.
    $this->gate->beginTransaction();
    $this->gate->exec('LOCK TABLE audit_logs IN SHARE MODE');
    $signIn = neighbourRaceFork($isolation, fn (): string => app(SignInFlow::class)->verifyCode(Surface::PatientApp, $move['old'], $code, $device)->step->value);
    neighbourRaceUntil($this->pdo, 1);
    // The confirm from the first device, stopped at its ticket by the second gate. It signs every other device out
    // at its end, so it will need that device row.
    $this->secondGate->beginTransaction();
    $this->secondGate->prepare("SELECT id FROM auth_tickets WHERE user_id = ? AND kind = 'phone_change' FOR UPDATE")->execute([$move['user']]);
    $confirm = neighbourRaceFork($isolation, fn () => neighbourRaceConfirm($move));
    neighbourRaceUntil($this->pdo, 2);
    // The sign-in goes on. Before round 4 it then waited for the user row the confirm held, as the FIRST of the two
    // to wait: PostgreSQL ends the one whose wait is older, and nothing runs a sign-in again (a confirm that is ended
    // is run again by its own transaction, which hid this pair in round 3).
    $this->gate->rollBack();
    neighbourRaceUntil($this->pdo, 2, $signIn, rowsOnly: true);
    $this->secondGate->rollBack();

    $results = ['signIn' => neighbourRaceAnswer($signIn), 'confirm' => neighbourRaceAnswer($confirm)];
    $state = neighbourRaceState($this->pdo, $move);
    $seen = json_encode(['results' => $results, 'state' => $state]);

    // The sign-in was first: it finishes, then the move signs that device out again with all the others.
    expect($results)->toBe(['signIn' => 'signed_in', 'confirm' => 'ok'], $seen)
        ->and($state['moved'])->toBeTrue($seen)
        ->and($state['request'])->toBe('completed', $seen)
        ->and($state['liveDevices'])->toBe(0, $seen)
        ->and($state['tokens'])->toBe(0, $seen);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('SignIn: a sign-in on a known device that meets a finished phone move never ends signed in without its second step', function (string $isolation): void {
    $move = neighbourRaceOpen(twoStepOn: false);
    [$trust, $code] = neighbourRaceCommitted(fn (): array => [
        FlowsFixtures::trustedDevice(User::query()->findOrFail($move['user']), 'patient_app'),
        neighbourRaceCode($move['old'], 'sign_in', Surface::PatientApp)[1],
    ]);
    app()->bind(SignInGates::class, fn (): SignInGates => new class implements SignInGates
    {
        public function consentIsCurrent(User $user): bool
        {
            return true;
        }

        public function mayRegister(string $phoneHash): bool
        {
            return true;
        }
    });
    $device = new DeviceInfo('patient_app', 'android', 'Dorodi app on Android', null, null, ['*' => $trust]);

    // The other order: the confirm holds the user row, the sign-in arrives, the confirm finishes first. The move
    // signed that device out, so the device is no longer known and the number is no longer the account's.
    $confirm = neighbourRaceConfirmHeldAtTicket($this->pdo, $this->gate, $move, $isolation);
    $signIn = neighbourRaceFork($isolation, fn (): string => app(SignInFlow::class)->verifyCode(Surface::PatientApp, $move['old'], $code, $device)->step->value);
    neighbourRaceUntil($this->pdo, 2, $signIn);
    $this->gate->rollBack();

    $results = ['confirm' => neighbourRaceAnswer($confirm), 'signIn' => neighbourRaceAnswer($signIn)];
    $state = neighbourRaceState($this->pdo, $move);
    $seen = json_encode(['results' => $results, 'state' => $state]);

    expect($results['confirm'])->toBe('ok', $seen)
        ->and($results['signIn'])->not->toBe('signed_in', $seen)
        ->and($results['signIn'])->not->toStartWith('error', $seen)
        ->and($state['moved'])->toBeTrue($seen)
        ->and($state['liveDevices'])->toBe(0, $seen)
        ->and($state['tokens'])->toBe(0, $seen);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('SignIn: "cancel" against a new phone move of the same account never deadlocks (R4-M1)', function (string $isolation): void {
    $move = neighbourRaceOpen();

    // The gate holds the user row. Cancel arrives first and waits for it; the start takes the request row and then
    // waits for the user row too (its new request references the user). Let go: cancel gets the user row first.
    $this->gate->beginTransaction();
    $this->gate->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$move['user']]);
    $cancel = neighbourRaceFork($isolation, fn () => app(StartPhoneChange::class)->cancel(User::query()->findOrFail($move['user']), $move['request']));
    neighbourRaceUntil($this->pdo, 1);
    $start = neighbourRaceFork($isolation, function () use ($move): void {
        Queue::fake();
        neighbourRaceStart($move);
    });
    neighbourRaceUntil($this->pdo, 2);
    $this->gate->rollBack();

    $results = ['cancel' => neighbourRaceAnswer($cancel), 'start' => neighbourRaceAnswer($start)];
    $state = neighbourRaceState($this->pdo, $move);
    $seen = json_encode(['results' => $results, 'state' => $state]);

    // The start replaced the old move before cancel could read it; the new move is the one left open.
    expect($results)->toBe(['cancel' => 'ok', 'start' => 'ok'], $seen)
        ->and($state['request'])->toBe('rejected', $seen)
        ->and($state['note'])->toBe('replaced by a new request', $seen)
        ->and($state['pending'])->toBe(1, $seen);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('SignIn: the owner freeze link against a new phone move of the same account never deadlocks (R4-M1)', function (): void {
    $move = neighbourRaceOpen();
    $freeze = neighbourRaceCommitted(fn (): string => app(IssueTicket::class)->handle(TicketKind::Freeze, Surface::PatientWeb,
        BlindIndex::of(BlindIndex::PHONE, '+88016'.random_int(10000000, 99999999)), 'patient', $move['user'])->ticket);

    // As above: the freeze waits for the user row first, the start holds the request row and waits behind it.
    // READ COMMITTED only, the level the app runs at: the freeze waits inside a nested transaction, which the
    // framework cannot run again after a serialization failure (the same limit as in PhoneMoveRaceTest).
    $this->gate->beginTransaction();
    $this->gate->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$move['user']]);
    $frozen = neighbourRaceFork('READ COMMITTED', fn () => app(FreezeFromLink::class)->handle($freeze));
    neighbourRaceUntil($this->pdo, 1);
    $start = neighbourRaceFork('READ COMMITTED', function () use ($move): void {
        Queue::fake();
        neighbourRaceStart($move);
    });
    neighbourRaceUntil($this->pdo, 2);
    $this->gate->rollBack();

    $results = ['freeze' => neighbourRaceAnswer($frozen), 'start' => neighbourRaceAnswer($start)];
    $state = neighbourRaceState($this->pdo, $move);
    $seen = json_encode(['results' => $results, 'state' => $state]);

    expect($results)->toBe(['freeze' => 'ok', 'start' => 'ok'], $seen)
        ->and($state['account'])->toBe('locked', $seen)
        ->and($state['request'])->toBe('rejected', $seen)
        ->and($state['moved'])->toBeFalse($seen);
});

it('SignIn: "sign out this device" while a confirm runs never deadlocks', function (string $isolation): void {
    $move = neighbourRaceOpen();
    $device = neighbourRaceCommitted(function () use ($move): string {
        FlowsFixtures::trustedDevice(User::query()->findOrFail($move['user']), 'patient_app');

        return (string) DB::table('device_sessions')->where('user_id', $move['user'])->whereNull('revoked_at')
            ->orderByDesc('created_at')->orderByDesc('id')->value('id');
    });
    $confirm = neighbourRaceConfirmHeldAtTicket($this->pdo, $this->gate, $move, $isolation);

    // The revoke takes the device row and then writes its `device_revoked` event, which references the account.
    // Before round 4 it waited there for the account row the confirm held, holding the device row the confirm signs
    // out at its end.
    $revoke = neighbourRaceFork($isolation, fn () => app(RevokeDeviceSession::class)->handle(User::query()->findOrFail($move['user']), $device));
    neighbourRaceUntil($this->pdo, 2, $revoke);
    $this->gate->rollBack();

    $results = ['confirm' => neighbourRaceAnswer($confirm), 'revoke' => neighbourRaceAnswer($revoke)];
    $state = neighbourRaceState($this->pdo, $move);
    $seen = json_encode(['results' => $results, 'state' => $state]);

    expect($results)->toBe(['confirm' => 'ok', 'revoke' => 'ok'], $seen)
        ->and($state['moved'])->toBeTrue($seen)
        ->and($state['request'])->toBe('completed', $seen)
        ->and($state['liveDevices'])->toBe(0, $seen);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('SignIn: "cancel" that arrives while a confirm is finishing leaves the finished move alone (R4-L6)', function (string $isolation): void {
    $move = neighbourRaceOpen();

    // The gate holds the two code rows: the confirm holds the account, the ticket and the request, and waits there.
    // Cancel arrives in that moment. As before round 3 (the request read without its lock, no account row) it read
    // the request as pending and then wrote "rejected" over the move the confirm had just finished.
    $this->gate->beginTransaction();
    $this->gate->prepare('SELECT id FROM otp_codes WHERE id IN (?, ?) FOR UPDATE')->execute([$move['oldCodeId'], $move['newCodeId']]);
    $confirm = neighbourRaceFork($isolation, fn () => neighbourRaceConfirm($move));
    neighbourRaceUntil($this->pdo, 1);
    $cancel = neighbourRaceFork($isolation, fn () => app(StartPhoneChange::class)->cancel(User::query()->findOrFail($move['user']), $move['request']));
    neighbourRaceUntil($this->pdo, 2);
    $this->gate->rollBack();

    $results = ['confirm' => neighbourRaceAnswer($confirm), 'cancel' => neighbourRaceAnswer($cancel)];
    $state = neighbourRaceState($this->pdo, $move);
    $seen = json_encode(['results' => $results, 'state' => $state]);

    expect($results)->toBe(['confirm' => 'ok', 'cancel' => 'ok'], $seen)
        ->and($state['moved'])->toBeTrue($seen)
        ->and($state['request'])->toBe('completed', $seen)
        ->and($state['note'])->toBeNull($seen);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('SignIn: a sign-up that takes the new number while a confirm runs ends the move with number_taken, never with a 500 (R4-L4)', function (): void {
    $move = neighbourRaceOpen();
    $confirm = neighbourRaceConfirmHeldAtTicket($this->pdo, $this->gate, $move, 'READ COMMITTED');

    // The sign-up has written the account of the new number and not committed yet: the confirm does not see it when
    // it checks the number, and its own write of the number then waits for it at the unique index. READ COMMITTED,
    // the level the app runs at.
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('neighbour_race_gate_2');
    DB::connection('neighbour_race_gate_2')->beginTransaction();
    try {
        $taker = FactorsFixtures::user(['PAT']);
        $taker->forceFill(['phone_enc' => $move['new'], 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $move['new'])])->save();
    } finally {
        DB::setDefaultConnection($default);
    }
    $this->gate->rollBack();
    neighbourRaceUntilStatement($this->pdo, 'update "users" set "phone_enc"');
    DB::connection('neighbour_race_gate_2')->commit();

    $results = ['confirm' => neighbourRaceAnswer($confirm)];
    $state = neighbourRaceState($this->pdo, $move);
    $seen = json_encode(['results' => $results, 'state' => $state]);

    // The answer the move gets when the account was there before: 409 number_taken, the move closed, nothing moved.
    expect($results['confirm'])->toBe('number_taken', $seen)
        ->and($state['moved'])->toBeFalse($seen)
        ->and($state['request'])->toBe('rejected', $seen)
        ->and($state['note'])->toBe('the new number already has an account', $seen)
        ->and(neighbourRaceValue($this->pdo, 'SELECT id FROM users WHERE phone_hash = ?::bytea', [$move['newHash']]))->toBe($taker->id);
});
