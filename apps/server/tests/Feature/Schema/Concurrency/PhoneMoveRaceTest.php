<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Actions\ConfirmPhoneChange;
use App\Modules\Accounts\Actions\FreezeFromLink;
use App\Modules\Accounts\Actions\StartPhoneChange;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\Models\OtpCode;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\OtpHasher;
use App\Modules\Foundation\Support\TicketKind;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FactorsFixtures;

/*
 * WP-07 verifier round 3, R3-M1 (plan-WP-07 decision 38, departure B-N10): the confirm of a phone move under a race,
 * at READ COMMITTED and REPEATABLE READ, with real commits. The real Actions run in forked children, each on its own
 * connection, released together at a barrier (the FactorsRaceTest pattern; phone-move-prefixed copies of its helpers,
 * Pest helpers are global functions, one name per suite).
 *
 * What must hold under every timing:
 * - the same right confirm sent twice (a double tap, a retry): the number moves exactly once, nothing is destroyed, no
 *   deadlock, and the second arrival gets the answer of the first;
 * - the right pair racing a pair with a typo: the right one always finishes; the typo is counted on its own code when
 *   it came first, or is told the step is already completed when it came second;
 * - two wrong pairs: every wrong try is counted once, never past otp.max_attempts; the try that uses the last one
 *   closes the move;
 * - the confirm racing "cancel" or the owner's freeze link: no deadlock, and the number has moved exactly when the
 *   request says completed.
 * "api" runs ConfirmPhoneChange::handle() as the API controller does; "web" adds what the web controller does on a
 * refusal (it closes the move on every refusal but a typo).
 *
 * Fixtures are committed through phone_move_race_a; every row made is removed at the end by its UUIDv7 key (triggers
 * off for that cleanup session only). Audit rows are removed by the time they were written instead: AuditLogger makes
 * their id from the clock's time, which the test clock holds at the start of the second, so those ids sort BEFORE the
 * marker and the key rule would leave them behind for the next test file of the same process.
 */

const PHONE_MOVE_RACE_CHILD = 'phone_move_race_child';

function phoneMoveRacePdo(): PDO
{
    $default = config('database.default');
    config(['database.connections.phone_move_race_a' => config("database.connections.{$default}")]);
    DB::purge('phone_move_race_a');
    $pdo = DB::connection('phone_move_race_a')->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

/**
 * Runs $work in $count forked children at once, each on its own connection at $isolation. One answer per child, in
 * the order of the child numbers: 'ok', the code of the refusal (CodeProblem, AuthProblem), or 'error: ...'.
 *
 * @param  Closure(int): mixed  $work  gets the child's number
 * @return list<string>
 */
function phoneMoveRaceParallel(int $count, string $isolation, Closure $work): array
{
    $config = config('database.connections.'.config('database.default'));
    $config['isolation_level'] = strtolower($isolation);
    config(['database.connections.'.PHONE_MOVE_RACE_CHILD => $config]);

    $children = [];
    for ($i = 0; $i < $count; $i++) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('phoneMoveRaceParallel: no socket pair');
        }
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('phoneMoveRaceParallel: fork failed');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            phoneMoveRaceChild($pair[1], $i, $work);
        }
        fclose($pair[1]);
        $children[$pid] = $pair[0];
    }

    // Barrier: every child has its connection open, then all start together.
    foreach ($children as $socket) {
        if (fread($socket, 5) !== 'ready') {
            throw new RuntimeException('phoneMoveRaceParallel: a child did not get ready');
        }
    }
    foreach ($children as $socket) {
        fwrite($socket, 'g');
    }

    $results = [];
    foreach ($children as $pid => $socket) {
        $results[] = trim((string) stream_get_contents($socket));
        fclose($socket);
        pcntl_waitpid($pid, $status);
    }

    return $results;
}

/** The child side: never returns. Keeps every inherited PDO alive (closing one would end the parent's session). */
function phoneMoveRaceChild(mixed $socket, int $number, Closure $work): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $result = 'error: no result';
    try {
        DB::setDefaultConnection(PHONE_MOVE_RACE_CHILD);
        DB::connection(PHONE_MOVE_RACE_CHILD)->statement("SET lock_timeout = '10s'");
        fwrite($socket, 'ready');
        fread($socket, 1);
        try {
            $work($number);
            $result = 'ok';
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

/**
 * @template T
 *
 * @param  Closure(): T  $make
 * @return T
 */
function phoneMoveRaceCommitted(Closure $make): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('phone_move_race_a');
    try {
        return DB::connection('phone_move_race_a')->transaction($make);
    } finally {
        DB::setDefaultConnection($default);
    }
}

function phoneMoveRaceCleanupSince(PDO $pdo, string $marker, string $since): void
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
    $pdo->prepare('DELETE FROM audit_logs WHERE created_at >= ?::timestamptz')->execute([$since]);
    $pdo->exec('SET session_replication_role = DEFAULT');
}

function phoneMoveRaceValue(PDO $pdo, string $sql, array $params = []): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
}

function phoneMoveRaceWrong(string $right): string
{
    return $right === '000000' ? '111111' : '000000';
}

/**
 * A committed open move, as StartPhoneChange leaves it: a patient on the old number, the pending request, the
 * `phone_change` ticket of $surface with the request id and the new number in its state, and one live code per number.
 *
 * @return array{user: string, request: string, ticket: string, surface: Surface, oldCode: string, newCode: string,
 *     oldCodeId: string, newCodeId: string, newHash: string}
 */
function phoneMoveRaceOpen(string $surfaceName): array
{
    $surface = $surfaceName === 'web' ? Surface::PatientWeb : Surface::PatientApp;

    return phoneMoveRaceCommitted(function () use ($surface): array {
        $old = '+88017'.random_int(10000000, 99999999);
        $new = '+88018'.random_int(10000000, 99999999);
        $oldHash = BlindIndex::of(BlindIndex::PHONE, $old);
        $newHash = BlindIndex::of(BlindIndex::PHONE, $new);
        $user = FactorsFixtures::user(['PAT']);
        $user->forceFill(['phone_enc' => $old, 'phone_hash' => $oldHash])->save();

        $request = new PhoneChangeRequest;
        $request->forceFill(['user_id' => $user->id, 'old_phone_hash' => $oldHash, 'new_phone_hash' => $newHash,
            'method' => 'old_and_new_codes', 'status' => 'pending'])->save();
        $ticket = app(IssueTicket::class)->handle(TicketKind::PhoneChange, $surface, $oldHash, $user->account_kind, $user->id,
            state: ['request_id' => (string) $request->getKey(), 'new' => $new])->ticket;

        $now = CarbonImmutable::now('UTC');
        $codes = [];
        foreach (['old' => [$oldHash, 'phone_change_old'], 'new' => [$newHash, 'phone_change_new']] as $which => [$hash, $purpose]) {
            $id = (string) Str::uuid7();
            $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
            OtpCode::query()->create(['id' => $id, 'phone_hash' => $hash, 'purpose' => $purpose, 'audience' => $surface->audience(),
                'code_hash' => app(OtpHasher::class)->hash($id, $code), 'attempts' => 0, 'expires_at' => $now->addMinutes(5),
                'created_at' => $now, 'updated_at' => $now]);
            $codes[$which] = [$id, $code];
        }

        return ['user' => $user->id, 'request' => (string) $request->getKey(), 'ticket' => $ticket, 'surface' => $surface,
            'oldCode' => $codes['old'][1], 'newCode' => $codes['new'][1], 'oldCodeId' => $codes['old'][0], 'newCodeId' => $codes['new'][0],
            'newHash' => Bytea::literal($newHash)];
    });
}

/** One confirm as its controller runs it, on the child's own connection (the web controller closes a refused move). */
function phoneMoveRaceConfirm(string $surfaceName, array $move, string $oldCode, string $newCode): void
{
    $user = User::query()->findOrFail($move['user']);
    $confirm = app(ConfirmPhoneChange::class);
    try {
        $confirm->handle($user, $move['surface'], $move['ticket'], $move['request'], $oldCode, $newCode, null);
    } catch (CodeProblem|AuthProblem $refused) {
        if ($surfaceName === 'web' && ! ($refused instanceof CodeProblem && $refused->problemCode === 'code_invalid')) {
            $confirm->close($user, $move['surface'], $move['ticket'], $move['request'], 'the move could not be finished');
        }
        throw $refused;
    }
}

/**
 * What the database holds after the race, read on the committed connection.
 *
 * @return array{moved: bool, request: string, ticketSpent: bool, oldCode: array{0: int, 1: bool}, newCode: array{0: int, 1: bool},
 *     phoneChangedEvents: int, freezeTickets: int, account: string}
 */
function phoneMoveRaceState(PDO $pdo, array $move): array
{
    $code = fn (string $id): array => [
        (int) phoneMoveRaceValue($pdo, 'SELECT attempts FROM otp_codes WHERE id = ?', [$id]),
        (bool) phoneMoveRaceValue($pdo, 'SELECT consumed_at IS NOT NULL FROM otp_codes WHERE id = ?', [$id]),
    ];

    return [
        'moved' => (bool) phoneMoveRaceValue($pdo, 'SELECT phone_hash = ?::bytea FROM users WHERE id = ?', [$move['newHash'], $move['user']]),
        'request' => (string) phoneMoveRaceValue($pdo, 'SELECT status FROM phone_change_requests WHERE id = ?', [$move['request']]),
        'ticketSpent' => (bool) phoneMoveRaceValue($pdo, "SELECT consumed_at IS NOT NULL FROM auth_tickets WHERE user_id = ? AND kind = 'phone_change'", [$move['user']]),
        'oldCode' => $code($move['oldCodeId']),
        'newCode' => $code($move['newCodeId']),
        'phoneChangedEvents' => (int) phoneMoveRaceValue($pdo, "SELECT count(*) FROM auth_events WHERE user_id = ? AND event = 'phone_changed'", [$move['user']]),
        'freezeTickets' => (int) phoneMoveRaceValue($pdo, "SELECT count(*) FROM auth_tickets WHERE user_id = ? AND kind = 'freeze'", [$move['user']]),
        'account' => (string) phoneMoveRaceValue($pdo, 'SELECT status FROM users WHERE id = ?', [$move['user']]),
    ];
}

/** The whole end state of a move that finished exactly once. */
function phoneMoveRaceMovedOnce(): array
{
    return ['moved' => true, 'request' => 'completed', 'ticketSpent' => true, 'phoneChangedEvents' => 1, 'freezeTickets' => 1];
}

beforeEach(function (): void {
    TestClock::install(CarbonImmutable::now('UTC')->startOfSecond()->format('Y-m-d H:i:s'));
    $this->pdo = phoneMoveRacePdo();
    $this->marker = (string) Str::uuid7();
    $this->since = (string) phoneMoveRaceValue($this->pdo, 'SELECT clock_timestamp()');
    // The children read the settings on their own connections: the catalogue is committed for the test when none is,
    // and removed after RefreshDatabase's rollback has let go of the rows.
    if ((int) phoneMoveRaceValue($this->pdo, 'SELECT count(*) FROM setting_definitions') === 0) {
        phoneMoveRaceCommitted(fn () => (new SettingDefinitionSeeder)->run());
        $pdo = $this->pdo;
        $this->beforeApplicationDestroyed(fn () => $pdo->exec('DELETE FROM setting_definitions'));
    }
    // Read once before the fork, so every child starts with the same cached values.
    $settings = app(SettingsService::class);
    foreach (['otp.max_attempts', 'auth.ticket_minutes', 'auth.ticket_max_minutes'] as $key) {
        $settings->int($key);
    }
});

afterEach(function (): void {
    if ($this->pdo->inTransaction()) {
        $this->pdo->rollBack();
    }
    phoneMoveRaceCleanupSince($this->pdo, $this->marker, $this->since);
});

it('SignIn: the same right phone-move confirm sent twice at once moves the number once, and both get the same answer (R3-M1)', function (string $isolation, string $surface): void {
    $move = phoneMoveRaceOpen($surface);

    $results = phoneMoveRaceParallel(2, $isolation, fn () => phoneMoveRaceConfirm($surface, $move, $move['oldCode'], $move['newCode']));

    $state = phoneMoveRaceState($this->pdo, $move);
    expect(['results' => $results, ...array_intersect_key($state, phoneMoveRaceMovedOnce())])
        ->toBe(['results' => ['ok', 'ok'], ...phoneMoveRaceMovedOnce()])
        ->and($state['oldCode'])->toBe([0, true])
        ->and($state['newCode'])->toBe([0, true]);
})->with(['READ COMMITTED', 'REPEATABLE READ'])->with(['api', 'web']);

it('SignIn: four of the same right phone-move confirm at once still move the number once, and none is refused (R3-M1)', function (string $surface): void {
    $move = phoneMoveRaceOpen($surface);

    $results = phoneMoveRaceParallel(4, 'READ COMMITTED', fn () => phoneMoveRaceConfirm($surface, $move, $move['oldCode'], $move['newCode']));

    $state = phoneMoveRaceState($this->pdo, $move);
    expect(['results' => $results, ...array_intersect_key($state, phoneMoveRaceMovedOnce())])
        ->toBe(['results' => ['ok', 'ok', 'ok', 'ok'], ...phoneMoveRaceMovedOnce()]);
})->with(['api', 'web']);

it('SignIn: the right phone-move pair racing a pair with a typo always finishes; the typo is counted or told the step is done (R3-M1, B-N10)', function (string $isolation, string $surface): void {
    $move = phoneMoveRaceOpen($surface);
    $typo = phoneMoveRaceWrong($move['newCode']);

    // Child 0 sends both right codes, child 1 the right old code beside a wrong new one.
    $results = phoneMoveRaceParallel(2, $isolation, fn (int $child) => phoneMoveRaceConfirm($surface, $move, $move['oldCode'], $child === 0 ? $move['newCode'] : $typo));

    $state = phoneMoveRaceState($this->pdo, $move);
    $seen = json_encode(['results' => $results, 'state' => $state]);
    expect($results[0])->toBe('ok', $seen)
        ->and($results[1])->toBeIn(['code_invalid', 'ticket_used'], $seen)
        ->and(array_intersect_key($state, phoneMoveRaceMovedOnce()))->toBe(phoneMoveRaceMovedOnce(), $seen)
        // The typo that came first was counted once on its own code; the one that came second counted nothing.
        ->and($state['newCode'])->toBe([$results[1] === 'code_invalid' ? 1 : 0, true], $seen)
        ->and($state['oldCode'])->toBe([0, true], $seen);
})->with(['READ COMMITTED', 'REPEATABLE READ'])->with(['api', 'web']);

it('SignIn: two wrong phone-move pairs at once are each counted once and leave the move open (B-N10, R5)', function (string $isolation): void {
    $move = phoneMoveRaceOpen('api');
    $typo = phoneMoveRaceWrong($move['newCode']);

    $results = phoneMoveRaceParallel(2, $isolation, fn () => phoneMoveRaceConfirm('api', $move, $move['oldCode'], $typo));

    $state = phoneMoveRaceState($this->pdo, $move);
    expect(['results' => $results, 'moved' => $state['moved'], 'request' => $state['request'], 'ticketSpent' => $state['ticketSpent'],
        'oldCode' => $state['oldCode'], 'newCode' => $state['newCode']])
        ->toBe(['results' => ['code_invalid', 'code_invalid'], 'moved' => false, 'request' => 'pending', 'ticketSpent' => false,
            'oldCode' => [0, false], 'newCode' => [2, false]]);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('SignIn: two wrong phone-move pairs at once on the last try never count past otp.max_attempts, and the move is closed (B-N10)', function (string $isolation): void {
    $move = phoneMoveRaceOpen('api');
    $typo = phoneMoveRaceWrong($move['newCode']);
    $this->pdo->prepare('UPDATE otp_codes SET attempts = 4 WHERE id = ?')->execute([$move['newCodeId']]);

    $results = phoneMoveRaceParallel(2, $isolation, fn () => phoneMoveRaceConfirm('api', $move, $move['oldCode'], $typo));

    $state = phoneMoveRaceState($this->pdo, $move);
    $seen = json_encode(['results' => $results, 'state' => $state]);
    sort($results);
    // One try used the last attempt and closed the move; the other came before it was closed or after.
    expect($results)->toBeIn([['phone_change_expired', 'phone_change_expired'], ['phone_change_expired', 'ticket_used']], $seen)
        ->and(['moved' => $state['moved'], 'request' => $state['request'], 'ticketSpent' => $state['ticketSpent'], 'newCode' => $state['newCode'], 'oldCode' => $state['oldCode']])
        ->toBe(['moved' => false, 'request' => 'rejected', 'ticketSpent' => true, 'newCode' => [5, true], 'oldCode' => [0, false]], $seen);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('SignIn: a right phone-move confirm racing "cancel" never deadlocks, and the number has moved exactly when the request says completed', function (string $isolation): void {
    $move = phoneMoveRaceOpen('web');

    $results = phoneMoveRaceParallel(2, $isolation, function (int $child) use ($move): void {
        if ($child === 0) {
            phoneMoveRaceConfirm('web', $move, $move['oldCode'], $move['newCode']);

            return;
        }
        app(StartPhoneChange::class)->cancel(User::query()->findOrFail($move['user']), $move['request']);
    });

    $state = phoneMoveRaceState($this->pdo, $move);
    $seen = json_encode(['results' => $results, 'state' => $state]);
    expect($results[1])->toBe('ok', $seen)
        ->and($results[0])->toBeIn(['ok', 'ticket_invalid'], $seen)
        ->and($state['request'])->toBe($results[0] === 'ok' ? 'completed' : 'rejected', $seen)
        ->and($state['moved'])->toBe($results[0] === 'ok', $seen)
        ->and($state['phoneChangedEvents'])->toBe($results[0] === 'ok' ? 1 : 0, $seen);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('SignIn: a right phone-move confirm racing the owner freeze link never deadlocks, and the number has moved exactly when the request says completed', function (string $isolation): void {
    $move = phoneMoveRaceOpen('api');
    // The link of an earlier move of the same account, still good.
    $freeze = phoneMoveRaceCommitted(fn (): string => app(IssueTicket::class)->handle(TicketKind::Freeze, Surface::PatientWeb,
        BlindIndex::of(BlindIndex::PHONE, '+88019'.random_int(10000000, 99999999)), 'patient', $move['user'])->ticket);

    $results = phoneMoveRaceParallel(2, $isolation, function (int $child) use ($move, $freeze): void {
        if ($child === 0) {
            phoneMoveRaceConfirm('api', $move, $move['oldCode'], $move['newCode']);

            return;
        }
        app(FreezeFromLink::class)->handle($freeze);
    });

    $state = phoneMoveRaceState($this->pdo, $move);
    $seen = json_encode(['results' => $results, 'state' => $state]);
    $frozen = $results[1] === 'ok';
    // At REPEATABLE READ only: a freeze that waited behind the confirm is ended by PostgreSQL ("could not serialize")
    // and changes nothing, so its link is still good for the next click. It cannot be run again by the framework,
    // because LockAccount::byOwnerLink waits inside FreezeFromLink's transaction. Never at READ COMMITTED, the level
    // the app runs at. A deadlock is never accepted.
    $lostAtRepeatableRead = $isolation === 'REPEATABLE READ' && $results[0] === 'ok' && str_contains($results[1], 'could not serialize');
    expect($frozen || $lostAtRepeatableRead)->toBeTrue($seen)
        ->and($results[0])->toBeIn(['ok', 'ticket_used'], $seen)
        ->and($state['account'])->toBe($frozen ? 'locked' : 'active', $seen)
        ->and($state['request'])->toBe($results[0] === 'ok' ? 'completed' : 'rejected', $seen)
        ->and($state['moved'])->toBe($results[0] === 'ok', $seen)
        ->and($state['ticketSpent'])->toBeTrue($seen);
})->with(['READ COMMITTED', 'REPEATABLE READ']);
