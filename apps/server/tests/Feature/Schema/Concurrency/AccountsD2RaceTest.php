<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Crypto\BlindIndex;
use App\Core\DataRights\ErasureRun;
use App\Core\Notify\Sms\SmsBinding;
use App\Core\Time\Clock;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Actions\ConfirmPhoneChange;
use App\Modules\Accounts\Actions\Family\RemoveFamilyAdult;
use App\Modules\Accounts\Actions\FreezeFromLink;
use App\Modules\Accounts\Actions\Moves\ObjectToNumberMove;
use App\Modules\Accounts\Actions\StartPhoneChange;
use App\Modules\Accounts\Actions\Support\SignOutPatientDevices;
use App\Modules\Accounts\Jobs\OpenSupportNumberMoveJob;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PhoneChangeEvidence;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\MoveDecision;
use App\Modules\Accounts\Support\StaffLookupPage;
use App\Modules\Accounts\Support\StaffLookups;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\Actions\TombstoneLogin;
use App\Modules\Foundation\Actions\UnlockAccount;
use App\Modules\Foundation\Models\OtpCode;
use App\Modules\Foundation\SignIn\DeviceInfo;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\OtpHasher;
use App\Modules\Foundation\Support\TicketKind;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RaceTurn;

/*
 * The races of a support number move (plan-WP-08 decision 37, group D2), at READ COMMITTED and REPEATABLE READ, with real
 * commits: the real job and the real Actions in forked children, each on its own connection. The first child signals
 * (RaceTurn) once its write is done inside its still-open transaction and holds its locks a while; the second starts only
 * after that signal. The harness is the one of AdminGrantApprovalRaceTest with its own prefix (Pest helpers are global
 * functions). Every row made is removed at the end by its UUIDv7 key.
 *
 * What must hold: one open request per account and per new number; one approval runs, and the account moves once; an
 * objection and an approval never both win, in either order; after "sign out everywhere" no code and no ticket from before
 * it is good for anything.
 */

const D2_RACE_CHILD = 'd2_race_child';

const D2_RACE_LEVELS = ['READ COMMITTED', 'REPEATABLE READ'];

function d2RacePdo(): PDO
{
    config(['database.connections.d2_race_a' => config('database.connections.'.config('database.default'))]);
    DB::purge('d2_race_a');
    $pdo = DB::connection('d2_race_a')->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

/** @param  list<mixed>  $params */
function d2RaceValue(PDO $pdo, string $sql, array $params = []): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
}

/**
 * @template T
 *
 * @param  Closure(): T  $make
 * @return T
 */
function d2RaceCommitted(Closure $make): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('d2_race_a');
    try {
        return DB::connection('d2_race_a')->transaction($make);
    } finally {
        DB::setDefaultConnection($default);
    }
}

/**
 * $first runs in a transaction it keeps open after its write; $second starts when that write is done.
 *
 * @return list<string> what each answered: 'ok', the code of an AccountsProblem, or 'error: ...'
 */
function d2RaceInOrder(string $isolation, string $turn, Closure $first, Closure $second): array
{
    $config = config('database.connections.'.config('database.default'));
    $config['isolation_level'] = strtolower($isolation);
    config(['database.connections.'.D2_RACE_CHILD => $config]);

    $works = [
        fn () => DB::transaction(function () use ($first, $turn): void {
            $first();
            RaceTurn::signal($turn);
            usleep(400_000);
        }),
        function () use ($second, $turn): void {
            RaceTurn::await($turn);
            $second();
        },
    ];
    $children = [];
    foreach ($works as $work) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = $pair === false ? -1 : pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('d2RaceInOrder: no child');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            d2RaceChild($pair[1], $work);
        }
        fclose($pair[1]);
        $children[$pid] = $pair[0];
    }
    $results = [];
    foreach ($children as $pid => $socket) {
        $results[] = trim((string) stream_get_contents($socket));
        fclose($socket);
        pcntl_waitpid($pid, $status);
    }

    return $results;
}

/**
 * $first runs in a transaction that stays open until $second waits for it; then $then runs in the same transaction. A pair
 * that never meets is an error, so no case passes with one side simply after the other (as accountsRaceOverlap).
 *
 * @return list<string>
 */
function d2RaceOverlap(string $isolation, string $turn, Closure $first, Closure $then, Closure $second): array
{
    $over = RaceTurn::path();
    try {
        return d2RaceInOrder($isolation, $turn, function () use ($first, $then, $turn, $over): void {
            $first();
            RaceTurn::signal($turn);
            $deadline = hrtime(true) + 60_000_000_000;
            while (! DB::scalar('SELECT EXISTS (SELECT 1 FROM pg_locks WHERE NOT granted AND pg_backend_pid() = ANY (pg_blocking_pids(pid)))')) {
                clearstatcache(true, $over);
                if (is_file($over) || hrtime(true) > $deadline) {
                    throw new RuntimeException('d2RaceOverlap: the second side did not wait for the first, the two never met');
                }
                usleep(10_000);
            }
            $then();
        }, function () use ($second, $over): void {
            try {
                $second();
            } finally {
                RaceTurn::signal($over);
            }
        });
    } finally {
        RaceTurn::cleanUp($over);
    }
}

/**
 * At READ COMMITTED one attempt only: a deadlock the Action would try again after is an error here; at REPEATABLE READ a
 * second view is the rule. Seen by a transaction that begins after one was rolled back, also when the second try ends in a
 * refusal, and not by a transaction around $work: an Action that looks something up in a short transaction of its own first
 * would else hold those locks to the end, and close a circle it never closes.
 */
function d2RaceOnce(string $isolation, Closure $work): Closure
{
    return function () use ($isolation, $work): void {
        [$rolledBack, $again] = [false, false];
        Event::listen(TransactionRolledBack::class, function () use (&$rolledBack): void {
            $rolledBack = true;
        });
        Event::listen(TransactionBeginning::class, function () use (&$rolledBack, &$again): void {
            $again = $again || $rolledBack;
        });
        $answer = null;
        try {
            $work();
        } catch (Throwable $answer) {
        }
        if ($again && $isolation === 'READ COMMITTED') {
            throw new RuntimeException('d2RaceOnce: it took a second attempt', previous: $answer);
        }
        if ($answer !== null) {
            throw $answer;
        }
    };
}

/** The child side: never returns. Keeps every inherited PDO alive (closing one would end the parent's session). */
function d2RaceChild(mixed $socket, Closure $work): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $result = 'error: no result';
    try {
        DB::setDefaultConnection(D2_RACE_CHILD);
        DB::connection(D2_RACE_CHILD)->statement("SET lock_timeout = '10s'");
        app()->forgetScopedInstances();
        // Who may act has its own tests: a fresh step-up in every child.
        app()->instance(StepUpGate::class, new class implements StepUpGate
        {
            public function isFresh(): bool
            {
                return true;
            }
        });
        try {
            $work();
            $result = 'ok';
        } catch (AccountsProblem $problem) {
            $result = $problem->problem;
        } catch (NotFoundHttpException) {
            $result = 'no_such_row';
        } catch (AuthProblem $problem) {
            $result = $problem->problem;
        } catch (CodeProblem $problem) {
            $result = $problem->problemCode;
        }
    } catch (Throwable $e) {
        $result = 'error: '.$e::class.': '.str_replace("\n", ' ', $e->getMessage()).' at '.$e->getFile().':'.$e->getLine();
    } finally {
        fwrite($socket, $result);
        fflush($socket);
        posix_kill(posix_getpid(), SIGKILL);
    }
    exit(1); // not reached
}

function d2RaceCleanupSince(PDO $pdo, string $marker): void
{
    $pdo->exec("SET lock_timeout = '0'");
    $pdo->exec('SET session_replication_role = replica');
    $pdo->prepare('DELETE FROM role_permissions WHERE role_id >= ?::uuid OR permission_id >= ?::uuid')->execute([$marker, $marker]);
    $tables = $pdo->query("SELECT c.relname FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.atttypid = 'uuid'::regtype
        WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        $pdo->prepare("DELETE FROM \"{$table}\" WHERE id >= ?::uuid")->execute([$marker]);
    }
    $pdo->prepare('DELETE FROM staff_profiles WHERE user_id >= ?::uuid')->execute([$marker]);
    $pdo->exec('SET session_replication_role = DEFAULT');
}

function d2RacePhone(): string
{
    return '+88017'.random_int(10000000, 99999999);
}

/** A committed patient login with their own person. */
function d2RacePatient(): User
{
    return d2RaceCommitted(function (): User {
        $phone = d2RacePhone();
        $user = User::factory()->create(['phone_enc' => $phone, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $phone)]);
        Person::factory()->create(['user_id' => $user->id]);

        return $user;
    });
}

/** The queued half of one submit for $user, with its own committed photo row. */
function d2RaceJob(User $user, string $new): Closure
{
    $evidence = d2RaceCommitted(fn (): string => PhoneChangeEvidence::factory()->create()->id);
    $old = (string) $user->phone_enc;

    return fn () => app()->call([new OpenSupportNumberMoveJob($evidence, $user->id, $old, $new, true, true), 'handle']);
}

/** A committed request of $user that $checker has checked. */
function d2RaceChecked(User $user, User $checker, string $new): PhoneChangeRequest
{
    d2RaceCommitted(fn () => d2RaceJob($user, $new)());
    $id = (string) d2RaceValue(test()->pdo, "SELECT id FROM phone_change_requests WHERE user_id = ? AND method = 'support_check'", [$user->id]);
    d2RaceCommitted(fn () => MoveFixtures::check($checker, $id, 'Video call at noon', 'Checked'));
    // CR-33: warned long enough ago to be approved.
    d2RaceCommitted(fn () => MoveFixtures::age($id, 72));

    return d2RaceCommitted(fn (): PhoneChangeRequest => PhoneChangeRequest::query()->findOrFail($id));
}

/** $user was moved away by mistake, the old number's link locked the account, and its holder's request back is checked. */
function d2RaceWayBack(User $user, User $checker): PhoneChangeRequest
{
    $old = (string) $user->phone_enc;
    d2RaceCommitted(fn () => MoveFixtures::wrongMove($user));
    $evidence = d2RaceCommitted(fn (): string => PhoneChangeEvidence::factory()->create()->id);
    d2RaceCommitted(fn () => app()->call([new OpenSupportNumberMoveJob($evidence, $user->id, $old, $old, true, true, true), 'handle']));
    $id = (string) d2RaceValue(test()->pdo, 'SELECT id FROM phone_change_requests WHERE user_id = ? AND returns', [$user->id]);
    d2RaceCommitted(fn () => MoveFixtures::check($checker, $id));
    d2RaceCommitted(fn () => MoveFixtures::age($id, 72));

    return d2RaceCommitted(fn (): PhoneChangeRequest => PhoneChangeRequest::query()->findOrFail($id));
}

/** @return array{0: mixed, 1: mixed, 2: bool, 3: bool} the request's status, the account's, is the number back, is the mark still there */
function d2RaceReturned(PDO $pdo, PhoneChangeRequest $request): array
{
    return [
        d2RaceValue($pdo, 'SELECT status FROM phone_change_requests WHERE id = ?', [$request->id]),
        d2RaceValue($pdo, 'SELECT status FROM users WHERE id = ?', [$request->user_id]),
        (bool) d2RaceValue($pdo, 'SELECT coalesce(u.phone_hash = r.new_phone_hash, false) FROM users u JOIN phone_change_requests r ON r.user_id = u.id WHERE r.id = ?', [$request->id]),
        (bool) d2RaceValue($pdo, 'SELECT frozen_phone_hash IS NOT NULL FROM users WHERE id = ?', [$request->user_id]),
    ];
}

/** @return array{0: mixed, 1: bool, 2: int, 3: int} status, did the number move, completed audits, objected audits */
function d2RaceState(PDO $pdo, PhoneChangeRequest $request, string $new): array
{
    $count = fn (string $action): int => (int) d2RaceValue($pdo, 'SELECT count(*) FROM audit_logs WHERE action = ? AND subject_id = ?', [$action, $request->id]);

    return [
        d2RaceValue($pdo, 'SELECT status FROM phone_change_requests WHERE id = ?', [$request->id]),
        d2RaceValue($pdo, "SELECT encode(phone_hash, 'hex') FROM users WHERE id = ?", [$request->user_id]) === bin2hex(BlindIndex::of(BlindIndex::PHONE, $new)),
        $count('phone_move.completed'),
        $count('phone_move.objected'),
    ];
}

/** A committed live code to the number of $user. */
function d2RaceCode(User $user, string $purpose): string
{
    $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
    d2RaceCommitted(function () use ($user, $purpose, $code): void {
        $id = (string) Str::uuid7();
        $now = app(Clock::class)->now();
        OtpCode::query()->create(['id' => $id, 'phone_hash' => $user->phone_hash, 'purpose' => $purpose, 'audience' => 'patient',
            'code_hash' => app(OtpHasher::class)->hash($id, $code), 'attempts' => 0, 'expires_at' => $now->addMinutes(5), 'created_at' => $now, 'updated_at' => $now]);
    });

    return $code;
}

beforeEach(function (): void {
    // The marker first, from the real clock, then the clock at the next whole second: ids the frozen clock makes sort after it.
    $this->marker = (string) Str::uuid7();
    TestClock::install(CarbonImmutable::now('UTC')->addSecond()->startOfSecond()->format('Y-m-d H:i:s'));
    config(['app.url' => 'https://dorodi.test']);
    // The warning to the owner must be sent, or no move is approved (review RW8D2, M-2).
    SmsBinding::register(app());
    $this->pdo = d2RacePdo();
    $this->turn = RaceTurn::path();
    $pdo = $this->pdo;
    if ((int) d2RaceValue($pdo, 'SELECT count(*) FROM setting_definitions') === 0) {
        d2RaceCommitted(fn () => (new SettingDefinitionSeeder)->run());
        $this->beforeApplicationDestroyed(fn () => $pdo->exec('DELETE FROM setting_definitions'));
    }
    if ((int) d2RaceValue($pdo, 'SELECT count(*) FROM permissions') === 0) {
        d2RaceCommitted(fn () => (new PermissionCatalogueSeeder)->run());
    }
    d2RaceCommitted(fn () => (new NotificationTemplateSeeder)->run());
    $this->user = d2RacePatient();
    [$this->checker, $this->approver, $this->third] = d2RaceCommitted(fn (): array => [
        AccessFixtures::staff(['OPS'], 'Ops Checker'), AccessFixtures::staff(['OPS'], 'Ops Approver'), AccessFixtures::staff(['ADM'], 'Admin Third'),
    ]);
    $this->new = d2RacePhone();
});

afterEach(function (): void {
    RaceTurn::cleanUp($this->turn);
    if ($this->pdo->inTransaction()) {
        $this->pdo->rollBack();
    }
    d2RaceCleanupSince($this->pdo, $this->marker);
});

it('opens one request when two submits of one account run at the same moment', function (string $isolation): void {
    $results = d2RaceInOrder($isolation, $this->turn, d2RaceJob($this->user, $this->new), d2RaceJob($this->user, d2RacePhone()));

    expect($results)->toBe(['ok', 'ok'])
        ->and((int) d2RaceValue($this->pdo, 'SELECT count(*) FROM phone_change_requests WHERE user_id = ?', [$this->user->id]))->toBe(1)
        // The second photo is tied to nothing and nobody is told twice.
        ->and((int) d2RaceValue($this->pdo, 'SELECT count(*) FROM phone_change_evidence WHERE request_id IS NOT NULL AND id >= ?::uuid', [$this->marker]))->toBe(1)
        ->and((int) d2RaceValue($this->pdo, "SELECT count(*) FROM auth_tickets WHERE user_id = ? AND kind = 'move_objection'", [$this->user->id]))->toBe(1);
})->with(D2_RACE_LEVELS);

it('opens one request when two accounts ask for one new number at the same moment', function (string $isolation): void {
    $other = d2RacePatient();

    $results = d2RaceInOrder($isolation, $this->turn, d2RaceJob($this->user, $this->new), d2RaceJob($other, $this->new));

    expect($results)->toBe(['ok', 'ok'])
        ->and((int) d2RaceValue($this->pdo, 'SELECT count(*) FROM phone_change_requests WHERE user_id = ?', [$this->user->id]))->toBe(1)
        ->and((int) d2RaceValue($this->pdo, 'SELECT count(*) FROM phone_change_requests WHERE user_id = ?', [$other->id]))->toBe(0);
})->with(D2_RACE_LEVELS);

it('moves the account once when two people approve at the same moment', function (string $isolation): void {
    $request = d2RaceChecked($this->user, $this->checker, $this->new);
    [$approver, $third] = [$this->approver, $this->third];

    $results = d2RaceInOrder($isolation, $this->turn,
        fn () => MoveFixtures::approve($approver, $request->id, 'All in order'),
        fn () => MoveFixtures::approve($third, $request->id, 'All in order'));

    expect($results)->toBe(['ok', 'phone_move_changed'])
        ->and(d2RaceState($this->pdo, $request, $this->new))->toBe(['completed', true, 1, 0])
        ->and(d2RaceValue($this->pdo, 'SELECT approved_by::text FROM phone_change_requests WHERE id = ?', [$request->id]))->toBe($approver->id);
})->with(D2_RACE_LEVELS);

it('moves nothing when the owner objects a moment before the approval', function (string $isolation): void {
    $request = d2RaceChecked($this->user, $this->checker, $this->new);
    [$user, $approver] = [$this->user, $this->approver];

    $results = d2RaceInOrder($isolation, $this->turn,
        fn () => app(ObjectToNumberMove::class)->bySignedIn($user, $request),
        fn () => MoveFixtures::approve($approver, $request->id, 'All in order'));

    expect($results)->toBe(['ok', 'phone_move_changed'])
        ->and(d2RaceState($this->pdo, $request, $this->new))->toBe(['rejected', false, 0, 1]);
})->with(D2_RACE_LEVELS);

it('tells the owner it is too late when the approval came a moment before the objection', function (string $isolation): void {
    $request = d2RaceChecked($this->user, $this->checker, $this->new);
    [$user, $approver] = [$this->user, $this->approver];

    $results = d2RaceInOrder($isolation, $this->turn,
        fn () => MoveFixtures::approve($approver, $request->id, 'All in order'),
        fn () => app(ObjectToNumberMove::class)->bySignedIn($user, $request));

    expect($results)->toBe(['ok', 'phone_move_closed'])
        ->and(d2RaceState($this->pdo, $request, $this->new))->toBe(['completed', true, 1, 0]);
})->with(D2_RACE_LEVELS);

it('leaves no code and no ticket good when "sign out everywhere" meets a code step, in either order (L-4)', function (string $isolation, string $purpose, bool $codeFirst): void {
    $code = d2RaceCode($this->user, $purpose);
    [$user, $staff, $phone] = [$this->user, $this->checker, (string) $this->user->phone_enc];
    $device = new DeviceInfo('patient_app', 'android', 'Dorodi app on Android', null, null, []);
    $codeStep = fn () => $purpose === 'pin_reset'
        ? app(SignInFlow::class)->verifyPinResetCode(Surface::PatientApp, $phone, $code)
        : app(SignInFlow::class)->verifyCode(Surface::PatientApp, $phone, $code, $device);
    $signOut = fn () => app(SignOutPatientDevices::class)->handle($staff, $user->id, 'The phone was stolen today');

    $results = $codeFirst
        ? d2RaceInOrder($isolation, $this->turn, $codeStep, $signOut)
        : d2RaceInOrder($isolation, $this->turn, $signOut, $codeStep);

    expect($results)->toBe($codeFirst ? ['ok', 'ok'] : ['ok', 'code_invalid'])
        ->and((int) d2RaceValue($this->pdo, 'SELECT count(*) FROM auth_tickets WHERE user_id = ? AND consumed_at IS NULL', [$user->id]))->toBe(0)
        ->and((int) d2RaceValue($this->pdo, 'SELECT count(*) FROM auth_tickets WHERE user_id = ?', [$user->id]))->toBe($codeFirst ? 1 : 0);
})->with(D2_RACE_LEVELS)->with(['pin_reset', 'sign_in'])->with(['the code first' => true, 'the sign-out first' => false]);

/*
 * The way back after a wrong move (review RW8D2, H-1) against everything else that settles the account.
 */
it('gives a number back or lets the unlock stand, never half of both', function (string $isolation, bool $approvalFirst): void {
    $request = d2RaceWayBack($this->user, $this->checker);
    [$user, $admin] = [$this->user, $this->third];
    $approve = fn () => MoveFixtures::approve($admin, $request->id);
    // Another admin than the one who approves: nobody waits for themself.
    $other = d2RaceCommitted(fn (): User => AccessFixtures::staff(['ADM'], 'Admin Fourth'));
    $unlock = fn () => app(UnlockAccount::class)->handle($other, $user->id, 'The holder of N proved to be the owner');

    $results = $approvalFirst
        ? d2RaceInOrder($isolation, $this->turn, $approve, $unlock)
        : d2RaceInOrder($isolation, $this->turn, $unlock, $approve);

    expect($results)->toBe($approvalFirst ? ['ok', 'not_found'] : ['ok', 'phone_move_account_changed'])
        ->and(d2RaceReturned($this->pdo, $request))->toBe($approvalFirst ? ['completed', 'active', true, false] : ['verified', 'active', false, false]);
})->with(D2_RACE_LEVELS)->with(['the approval first' => [true], 'the unlock first' => [false]]);

it('lets no freeze link of the thief\'s number lock the account the owner has just got back', function (string $isolation, bool $approvalFirst): void {
    $request = d2RaceWayBack($this->user, $this->checker);
    [$user, $admin] = [$this->user, $this->third];
    $thief = (string) d2RaceCommitted(fn () => $user->refresh()->phone_hash);
    $link = d2RaceCommitted(fn (): string => app(IssueTicket::class)->handle(TicketKind::Freeze, Surface::PatientWeb, $thief, 'patient', $user->id)->ticket);
    $approve = fn () => MoveFixtures::approve($admin, $request->id);
    $freeze = fn () => app(FreezeFromLink::class)->handle($link);

    // The approval holds the account and will spend the link: whoever took the link first and then waited closed a circle.
    $results = $approvalFirst
        ? d2RaceOverlap($isolation, $this->turn, fn () => app(MoveDecision::class)->take($admin, $request->id, ['verified']), $approve, d2RaceOnce($isolation, $freeze))
        : d2RaceInOrder($isolation, $this->turn, $freeze, $approve);

    expect($results)->toBe($approvalFirst ? ['ok', 'ticket_used'] : ['ok', 'ok'])
        ->and(d2RaceReturned($this->pdo, $request))->toBe(['completed', 'active', true, false]);
})->with(D2_RACE_LEVELS)->with(['the approval first' => [true], 'the link first' => [false]]);

it('gives nothing back to an account that is erased, and erases one that was just given back', function (string $isolation, bool $approvalFirst): void {
    $request = d2RaceWayBack($this->user, $this->checker);
    [$user, $admin] = [$this->user, $this->third];
    $person = (string) d2RaceValue($this->pdo, 'SELECT id FROM persons WHERE user_id = ?', [$user->id]);
    $approve = fn () => MoveFixtures::approve($admin, $request->id);
    $erase = fn () => app(TombstoneLogin::class)->handle($user, new ErasureRun('data_rights', 'data_rights.deletion_request', $request->id, (string) Str::uuid7(), $person));

    $results = $approvalFirst
        ? d2RaceInOrder($isolation, $this->turn, $approve, fn () => DB::transaction($erase, 2))
        : d2RaceInOrder($isolation, $this->turn, $erase, $approve);

    expect($results)->toBe($approvalFirst ? ['ok', 'ok'] : ['ok', 'phone_move_account_changed'])
        ->and(d2RaceReturned($this->pdo, $request))->toBe([$approvalFirst ? 'completed' : 'verified', 'erased', false, false]);
})->with(D2_RACE_LEVELS)->with(['the approval first' => [true], 'the erasure first' => [false]]);

/*
 * The guards no test saw (review RW8D2, section 9): each case below fails when its one guard is taken out.
 */
it('U2: an approval and the owner\'s own move with both codes take the account first, and never close a circle', function (string $isolation): void {
    $own = d2RacePhone();
    $started = d2RaceCommitted(fn (): array => app(StartPhoneChange::class)->handle($this->user->refresh(), Surface::PatientApp, $own, 'en'));
    [$oldCode, $newCode] = d2RaceCommitted(fn (): array => [AccountsFlowsFixtures::codeFor((string) $this->user->phone_enc), AccountsFlowsFixtures::codeFor($own)]);
    $request = d2RaceChecked($this->user, $this->checker, $this->new);
    [$user, $approver] = [$this->user, $this->approver];

    $results = d2RaceOverlap($isolation, $this->turn,
        fn () => app(MoveDecision::class)->take($approver, $request->id, ['verified']),
        fn () => MoveFixtures::approve($approver, $request->id),
        d2RaceOnce($isolation, fn () => app(ConfirmPhoneChange::class)->handle($user, Surface::PatientApp, $started['ticket'], $started['requestId'], $oldCode, $newCode, null)));

    expect($results[0])->toBe('ok')
        ->and($results[1])->not->toBe('ok')
        ->and($results[1])->not->toStartWith('error')
        ->and(d2RaceState($this->pdo, $request, $this->new))->toBe(['completed', true, 1, 0]);
})->with(D2_RACE_LEVELS);

it('U5: a sign-up that takes the new number in the same moment makes the approval a 409 that writes nothing', function (string $isolation): void {
    $request = d2RaceChecked($this->user, $this->checker, $this->new);
    [$approver, $new] = [$this->approver, $this->new];

    $results = d2RaceOverlap($isolation, $this->turn,
        fn () => User::factory()->create(['phone_enc' => $new, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $new), 'account_kind' => 'patient']),
        fn () => null,
        fn () => MoveFixtures::approve($approver, $request->id));

    expect($results)->toBe(['ok', 'phone_move_unavailable'])
        ->and(d2RaceState($this->pdo, $request, $new))->toBe(['verified', false, 0, 0])
        ->and((int) d2RaceValue($this->pdo, 'SELECT count(*) FROM auth_tickets WHERE user_id = ? AND consumed_at IS NOT NULL', [$request->user_id]))->toBe(0);
})->with(D2_RACE_LEVELS);

it('U11: an objection by the link waits for an approval in flight before it takes its ticket, and then says the account has moved', function (string $isolation): void {
    $request = d2RaceChecked($this->user, $this->checker, $this->new);
    [$approver, $phone] = [$this->approver, (string) $this->user->phone_enc];
    $text = d2RaceCommitted(fn (): string => AccessFixtures::texts($phone, 'accounts.phone_move_requested')[0]);
    preg_match('~/phone-move/object/([A-Za-z0-9_-]{43})~', $text, $found);

    $results = d2RaceOverlap($isolation, $this->turn,
        fn () => app(MoveDecision::class)->take($approver, $request->id, ['verified']),
        fn () => MoveFixtures::approve($approver, $request->id),
        d2RaceOnce($isolation, function () use ($found): void {
            $state = app(ObjectToNumberMove::class)->byLink($found[1]);
            if ($state !== ObjectToNumberMove::MOVED) {
                throw new RuntimeException('the link says '.$state);
            }
        }));

    expect($results)->toBe(['ok', 'ok'])
        ->and(d2RaceState($this->pdo, $request, $this->new))->toBe(['completed', true, 1, 0]);
})->with(D2_RACE_LEVELS);

it('U12: two look-ups of one staff user at the line tell the admins exactly once', function (string $isolation): void {
    $staff = $this->checker;
    [$patient, $line] = [$this->user, 10];
    $person = d2RaceCommitted(fn (): Person => Person::query()->where('user_id', $patient->id)->firstOrFail());
    $search = function () use ($staff, $patient, $person): void {
        Auth::setUser($staff);
        app(AuditContext::class)->setActorRole('OPS');
        $request = Request::create('/admin/accounts/search', 'POST');
        $request->setLaravelSession(new Store('dorodi_session', new ArraySessionHandler(120)));
        $request->setUserResolver(fn (): User => $staff);
        app(StaffLookups::class)->open($request, StaffLookupPage::Accounts, $patient, $person, 'A caller gave this number on the phone');
    };
    d2RaceCommitted(function () use ($line, $search): void {
        MoveFixtures::setting('accounts.patient_lookup_daily_alert', $line);
        foreach (range(1, $line - 1) as $n) {
            $search();
        }
    });

    $results = d2RaceOverlap($isolation, $this->turn, $search, fn () => null, $search);

    expect($results)->toBe(['ok', 'ok'])
        ->and((int) d2RaceValue($this->pdo, 'SELECT count(*) FROM audit_logs WHERE action = ? AND actor_user_id = ?', [StaffLookups::SEARCHED_ACCOUNT, $staff->id]))->toBe($line + 1)
        ->and((int) d2RaceValue($this->pdo, 'SELECT count(*) FROM audit_logs WHERE action = ? AND subject_id = ?', [StaffLookups::ALERTED, $staff->id]))->toBe(1);
})->with(D2_RACE_LEVELS);

it('takes the families before the account, as every family Action does: a removal in one of them and the way back both finish', function (string $isolation, bool $approvalFirst): void {
    // The thief let an adult in and gave them the family; that adult now takes out one who was there before.
    [$added, $older, $group] = [d2RacePatient(), d2RacePatient(), null];
    $rows = d2RaceCommitted(function () use ($added, $older, &$group): array {
        $person = fn (User $user): Person => Person::query()->where('user_id', $user->id)->firstOrFail();
        $group = PeopleFixtures::group($person($this->user));
        $rows = array_map(fn (User $user): string => PeopleFixtures::adult($group, $person($user))->id, [$added, $older]);
        AccountInvitation::factory()->create(['family_group_id' => $group->id, 'invited_by' => $this->user->id, 'phone_hash' => $added->phone_hash,
            'status' => 'accepted', 'accepted_user_id' => $added->id, 'responded_at' => now(), 'created_at' => now()]);
        FamilyMember::query()->whereKey($rows[1])->update(['joined_at' => now()->subDays(3)]);
        FamilyMember::query()->where('family_group_id', $group->id)->where('member_role', 'holder')->update(['member_role' => 'adult']);
        FamilyMember::query()->whereKey($rows[0])->update(['member_role' => 'holder']);
        FamilyGroup::query()->whereKey($group->id)->update(['holder_member_id' => $rows[0]]);

        return $rows;
    });
    $request = d2RaceWayBack($this->user, $this->checker);
    $admin = $this->third;
    $approve = fn () => MoveFixtures::approve($admin, $request->id);
    $remove = fn () => app(RemoveFamilyAdult::class)->handle($added, $group->id, $rows[1]);

    // The removal holds the family and then wants the account, whose roles it syncs. An approval that held the account and
    // then asked for the family closed a circle.
    $results = $approvalFirst
        ? d2RaceInOrder($isolation, $this->turn, $approve, $remove)
        : d2RaceOverlap($isolation, $this->turn, fn () => app(Families::class)->lock($group->id), $remove, d2RaceOnce($isolation, $approve));

    expect($results)->toBe($approvalFirst ? ['ok', 'no_such_row'] : ['ok', 'ok'])
        ->and(d2RaceReturned($this->pdo, $request))->toBe(['completed', 'active', true, false])
        ->and(d2RaceValue($this->pdo, 'SELECT holder_user_id FROM family_groups WHERE id = ?', [$group->id]))->toBe($this->user->id)
        ->and((bool) d2RaceValue($this->pdo, 'SELECT left_at IS NOT NULL FROM family_members WHERE id = ?', [$rows[0]]))->toBeTrue()
        ->and((bool) d2RaceValue($this->pdo, 'SELECT left_at IS NOT NULL FROM family_members WHERE id = ?', [$rows[1]]))->toBe(! $approvalFirst);
})->with(D2_RACE_LEVELS)->with(['the approval first' => [true], 'the removal first' => [false]]);
