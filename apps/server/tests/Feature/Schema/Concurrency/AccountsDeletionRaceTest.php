<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Crypto\BlindIndex;
use App\Core\Crypto\InviteCodeMac;
use App\Core\Notify\Jobs\SendMessage;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\Outbox;
use App\Core\Notify\Sms\SmsBinding;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Actions\DataRights\AcceptDeletion;
use App\Modules\Accounts\Actions\DataRights\CancelDataRequest;
use App\Modules\Accounts\Actions\DataRights\KeepAccount;
use App\Modules\Accounts\Actions\DataRights\KeepDependant;
use App\Modules\Accounts\Actions\DataRights\PlaceLegalHold;
use App\Modules\Accounts\Actions\DataRights\UndoDeletionAccept;
use App\Modules\Accounts\Actions\Family\LeaveFamily;
use App\Modules\Accounts\Actions\Family\RemoveDependant;
use App\Modules\Accounts\Actions\Invitations\AcceptInvitation;
use App\Modules\Accounts\Actions\Moves\ApproveSupportNumberMove;
use App\Modules\Accounts\Actions\Support\SyncPatientSideRoles;
use App\Modules\Accounts\Jobs\NoteOwnerWarnedJob;
use App\Modules\Accounts\Jobs\OpenSupportNumberMoveJob;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PhoneChangeEvidence;
use App\Modules\Accounts\Support\AccountPermissions;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\DeletionRefused;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Foundation\Actions\UnlockAccount;
use App\Modules\Foundation\SignIn\DeviceInfo;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\SignInStep;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\TicketKind;
use Carbon\CarbonImmutable;
use Database\Seeders\Accounts\ConsentDocumentSeeder;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\RaceTurn;

/*
 * The races of WP-08 part F1 (plan-WP-08 decisions 33 and 51, CR-28): switching a person off and on again against whatever
 * else happens to them at that moment. The real Actions in forked children, each on its own connection, the second started
 * once the first has written and still holds its transaction open (RaceTurn), at both isolation levels, with real commits.
 * The pattern and the cleanup are the ones of AccountsD1RaceTest (copied, not called). Helpers carry the prefix waitRace.
 */

const WAIT_RACE_LEVELS = ['READ COMMITTED', 'REPEATABLE READ'];
const WAIT_RACE_CHILD = 'wait_race_child';

function waitRacePdo(string $name): PDO
{
    config(["database.connections.{$name}" => config('database.connections.'.config('database.default'))]);
    DB::purge($name);
    $pdo = DB::connection($name)->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

/** @param  list<mixed>  $params */
function waitRaceValue(PDO $pdo, string $sql, array $params = []): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
}

/**
 * Runs $make in a committed transaction on the fixture connection, with the factories writing there.
 *
 * @template T
 *
 * @param  Closure(): T  $make
 * @return T
 */
function waitRaceCommitted(Closure $make): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('wait_race');
    try {
        return DB::connection('wait_race')->transaction($make);
    } finally {
        DB::setDefaultConnection($default);
    }
}

function waitRaceCleanup(PDO $pdo, string $marker, bool $definitions): void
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
    if ($definitions) {
        $pdo->exec('DELETE FROM setting_definitions');
    }
    $pdo->exec('SET session_replication_role = DEFAULT');
}

/** The child side: never returns. Keeps every inherited PDO alive (closing one would end the parent's session). */
function waitRaceChild(mixed $socket, Closure $work): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $result = 'error: no result';
    try {
        DB::setDefaultConnection(WAIT_RACE_CHILD);
        DB::connection(WAIT_RACE_CHILD)->statement("SET lock_timeout = '10s'");
        // Loading the classes takes longer than the first child waits: before the turn, not inside it.
        array_map(app(...), [AcceptDeletion::class, UndoDeletionAccept::class, KeepAccount::class, KeepDependant::class, CancelDataRequest::class, PlaceLegalHold::class,
            LeaveFamily::class, RemoveDependant::class, LockAccount::class, UnlockAccount::class, SignInFlow::class,
            ApproveSupportNumberMove::class, AcceptInvitation::class]);
        app()->forgetScopedInstances();
        app()->instance(StepUpGate::class, new class implements StepUpGate
        {
            public function isFresh(): bool
            {
                return true;
            }
        });
        fwrite($socket, 'ready');
        fread($socket, 1);
        try {
            $answer = $work();
            $result = is_string($answer) ? $answer : 'ok';
        } catch (AccountsProblem|AuthProblem|DeletionRefused $problem) {
            $result = $problem->problem;
        } catch (CodeProblem $problem) {
            $result = $problem->problemCode;
        } catch (NotFoundHttpException) {
            $result = 'not_found';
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

/**
 * $first runs in a transaction that stays open for a moment after its write; $second starts once that write is done.
 *
 * @return array{0: string, 1: string} what each child answered: 'ok' (or its own word), a problem code, 'not_found' or 'error: ...'
 */
function waitRaceInTurn(string $isolation, Closure $first, Closure $second): array
{
    $config = config('database.connections.'.config('database.default'));
    $config['isolation_level'] = strtolower($isolation);
    config(['database.connections.'.WAIT_RACE_CHILD => $config]);
    $turn = RaceTurn::path();
    $works = [
        fn () => DB::transaction(function () use ($first, $turn): mixed {
            $answer = $first();
            RaceTurn::signal($turn);
            usleep(300_000);

            return $answer;
        }),
        function () use ($second, $turn): mixed {
            RaceTurn::await($turn);

            return $second();
        },
    ];

    $children = [];
    foreach ($works as $work) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = $pair === false ? -1 : pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('waitRaceInTurn: no child');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            waitRaceChild($pair[1], $work);
        }
        fclose($pair[1]);
        $children[$pid] = $pair[0];
    }
    foreach ($children as $socket) {
        fread($socket, 5);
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
    RaceTurn::cleanUp($turn);

    return $results;
}

/** A committed patient with a login and the current consent. @return array{0: User, 1: Person} */
function waitRacePatient(): array
{
    return waitRaceCommitted(function (): array {
        $phone = '+88017'.random_int(10000000, 99999999);
        $user = User::factory()->create(['phone_enc' => $phone, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $phone)]);
        $person = Person::factory()->create(['user_id' => $user->id]);
        FlowsFixtures::consent($user, $person->id);

        return [$user->refresh(), $person];
    });
}

function waitRaceAdmin(string $name = 'Admin One'): User
{
    return waitRaceCommitted(fn (): User => AccessFixtures::staff(['ADM'], $name));
}

/** A committed deletion request operations are working on. */
function waitRaceAsked(User $user, Person $person): DataRightsRequest
{
    return waitRaceCommitted(fn (): DataRightsRequest => DeletionFixtures::asked($person, $user));
}

/** A committed accepted deletion. */
function waitRaceOff(User $user, Person $person): DataRightsRequest
{
    return waitRaceCommitted(fn (): DataRightsRequest => DeletionFixtures::off($person, $user));
}

/** A committed ticket past the code and the PIN. */
function waitRaceTicket(User $user): string
{
    return waitRaceCommitted(fn (): string => app(IssueTicket::class)->handle(TicketKind::SecondStep, Surface::PatientApp, (string) $user->phone_hash, 'patient', $user->id,
        state: ['stage' => 'gates', 'second_step' => true])->ticket);
}

/** The accept as an admin sends it. */
function waitRaceAccept(User $admin, DataRightsRequest $request, User $asker): Closure
{
    $typed = substr((string) $asker->phone_enc, -3);

    return fn () => app(AcceptDeletion::class)->handle($admin, $request->id, $typed);
}

/** The status of the request and of the login (null without one), and whether the two agree. @return array{0: string, 1: string|null} */
function waitRaceState(PDO $pdo, DataRightsRequest $request): array
{
    $row = $pdo->prepare('SELECT r.status, u.status AS login, u.closed_at FROM data_rights_requests r JOIN persons p ON p.id = r.person_id LEFT JOIN users u ON u.id = p.user_id WHERE r.id = ?');
    $row->execute([$request->id]);
    $found = $row->fetch(PDO::FETCH_ASSOC);
    if ($found['login'] !== null) {
        expect($found['closed_at'] !== null)->toBe($found['status'] === 'switched_off');
    }

    return [$found['status'], $found['login']];
}

function waitRaceCount(PDO $pdo, string $table, string $where, array $params): int
{
    return (int) waitRaceValue($pdo, "SELECT count(*) FROM {$table} WHERE {$where}", $params);
}

/**
 * A committed family: Salma holds it, Karim is its other managing adult, and one child.
 *
 * @return array{salma: User, holder: Person, karim: User, own: Person, group: FamilyGroup, child: Person}
 */
function waitRaceFamily(): array
{
    [$salma, $holder] = waitRacePatient();
    [$karim, $own] = waitRacePatient();

    return waitRaceCommitted(function () use ($salma, $holder, $karim, $own): array {
        $group = FamilyGroup::factory()->create(['max_members_snapshot' => 6]);
        FamilyMember::factory()->holder()->create(['family_group_id' => $group->id, 'person_id' => $holder->id]);
        FamilyMember::factory()->adult()->create(['family_group_id' => $group->id, 'person_id' => $own->id]);
        $child = Person::factory()->dependant()->create(['display_name' => 'Tuni']);
        FamilyMember::factory()->dependant()->create(['family_group_id' => $group->id, 'person_id' => $child->id]);
        foreach ([$salma, $karim] as $user) {
            app(SyncPatientSideRoles::class)->handle($user);
        }

        return ['salma' => $salma, 'holder' => $holder, 'karim' => $karim, 'own' => $own, 'group' => $group->refresh(), 'child' => $child];
    });
}

beforeEach(function (): void {
    // The marker first, then the clock frozen at the next whole second, so every id made from here sorts after the marker.
    $this->marker = (string) Str::uuid7();
    $this->clock = TestClock::install(CarbonImmutable::now('UTC')->addSecond()->startOfSecond()->format('Y-m-d H:i:s'));
    $this->a = waitRacePdo('wait_race');
    $pdo = $this->a;
    $marker = $this->marker;
    $definitions = (int) waitRaceValue($pdo, 'SELECT count(*) FROM setting_definitions') === 0;
    // After the test's own transaction has rolled back, so nothing it holds is in the way.
    $this->beforeApplicationDestroyed(fn () => waitRaceCleanup($pdo, $marker, $definitions));
    waitRaceCommitted(function () use ($definitions): void {
        if ($definitions) {
            (new SettingDefinitionSeeder)->run();
        }
        (new PermissionCatalogueSeeder)->run();
        (new ConsentDocumentSeeder)->run();
        (new NotificationTemplateSeeder)->run();
    });
    SmsBinding::register(app());
    DeletionFixtures::everythingIsBuilt();
    Queue::fake();
});

it('an accept against the person\'s own cancel: the first one stands, the other hears it', function (string $goesFirst, string $isolation): void {
    [$user, $person] = waitRacePatient();
    $request = waitRaceAsked($user, $person);
    $moves = ['accept' => waitRaceAccept(waitRaceAdmin(), $request, $user), 'cancel' => fn () => app(CancelDataRequest::class)->handle($user, $request->id)];

    $results = waitRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'accept' ? 'cancel' : 'accept']);

    expect($results)->toBe($goesFirst === 'accept' ? ['ok', 'request_switched_off'] : ['ok', 'request_cancelled'])
        ->and(waitRaceState($this->a, $request))->toBe($goesFirst === 'accept' ? ['switched_off', 'closed'] : ['cancelled', 'active'])
        ->and(waitRaceCount($this->a, 'message_logs', "template_key = 'accounts.deletion_accepted' AND id >= ?", [$this->marker]))->toBe($goesFirst === 'accept' ? 1 : 0);
})->with(['accept', 'cancel'])->with(WAIT_RACE_LEVELS);

it('an accept against a legal hold being placed: nobody is accepted under a hold, and a hold after it still stands', function (string $goesFirst, string $isolation): void {
    [$user, $person] = waitRacePatient();
    $request = waitRaceAsked($user, $person);
    $admin = waitRaceAdmin();
    $moves = ['accept' => waitRaceAccept($admin, $request, $user), 'hold' => fn () => app(PlaceLegalHold::class)->handle($admin, 'person', $person->id, 'Court order 12 of 2027, Barguna')];

    $results = waitRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'accept' ? 'hold' : 'accept']);

    expect($results)->toBe($goesFirst === 'accept' ? ['ok', 'ok'] : ['ok', 'legal_hold'])
        ->and(waitRaceState($this->a, $request))->toBe($goesFirst === 'accept' ? ['switched_off', 'closed'] : ['in_progress', 'active'])
        ->and(waitRaceCount($this->a, 'legal_holds', 'person_id = ?', [$person->id]))->toBe(1);
})->with(['accept', 'hold'])->with(WAIT_RACE_LEVELS);

it('two admins accept one request: one accept, one text, one audit row', function (string $isolation): void {
    [$user, $person] = waitRacePatient();
    $request = waitRaceAsked($user, $person);
    [$one, $two] = [waitRaceAdmin(), waitRaceAdmin('Admin Two')];

    $results = waitRaceInTurn($isolation, waitRaceAccept($one, $request, $user), waitRaceAccept($two, $request, $user));

    expect($results)->toBe(['ok', 'request_switched_off'])
        ->and(waitRaceState($this->a, $request))->toBe(['switched_off', 'closed'])
        ->and(waitRaceValue($this->a, 'SELECT accepted_by FROM data_rights_requests WHERE id = ?', [$request->id]))->toBe($one->id)
        ->and(waitRaceCount($this->a, 'audit_logs', "subject_id = ? AND action = 'deletion.accepted'", [$request->id]))->toBe(1)
        ->and(waitRaceCount($this->a, 'message_logs', "template_key = 'accounts.deletion_accepted' AND id >= ?", [$this->marker]))->toBe(1);
})->with(WAIT_RACE_LEVELS);

it('the two adults of one family accepted together: the second is the last one who can keep the child, and is refused', function (string $isolation): void {
    ['salma' => $salma, 'holder' => $holder, 'karim' => $karim, 'own' => $own] = waitRaceFamily();
    [$one, $two] = [waitRaceAsked($salma, $holder), waitRaceAsked($karim, $own)];
    $admin = waitRaceAdmin();

    $results = waitRaceInTurn($isolation, waitRaceAccept($admin, $one, $salma), waitRaceAccept($admin, $two, $karim));

    expect($results)->toBe(['ok', 'last_adult_with_dependants'])
        ->and(waitRaceState($this->a, $one))->toBe(['switched_off', 'closed'])
        ->and(waitRaceState($this->a, $two))->toBe(['in_progress', 'active']);
})->with(WAIT_RACE_LEVELS);

it('an accept of the holder against the other adult leaving: somebody who can sign in stays with the child', function (string $goesFirst, string $isolation): void {
    ['salma' => $salma, 'holder' => $holder, 'karim' => $karim, 'group' => $group] = waitRaceFamily();
    $request = waitRaceAsked($salma, $holder);
    $moves = ['accept' => waitRaceAccept(waitRaceAdmin(), $request, $salma), 'leave' => fn () => app(LeaveFamily::class)->handle($karim, $group->id)];

    $results = waitRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'accept' ? 'leave' : 'accept']);

    expect($results)->toBe(['ok', 'last_adult_with_dependants'])
        ->and(waitRaceState($this->a, $request))->toBe($goesFirst === 'accept' ? ['switched_off', 'closed'] : ['in_progress', 'active'])
        ->and(waitRaceCount($this->a, 'family_members', "family_group_id = ? AND member_role = 'adult' AND left_at IS NULL", [$group->id]))->toBe($goesFirst === 'accept' ? 1 : 0);
})->with(['accept', 'leave'])->with(WAIT_RACE_LEVELS);

it('an accept for a child against the removal of that child: never both', function (string $goesFirst, string $isolation): void {
    ['salma' => $salma, 'karim' => $karim, 'group' => $group, 'child' => $child] = waitRaceFamily();
    $request = waitRaceAsked($karim, $child);
    $moves = [
        'accept' => waitRaceAccept(waitRaceAdmin(), $request, $karim),
        'remove' => function () use ($salma, $group, $child): void {
            auth()->setUser($salma);
            app(RemoveDependant::class)->handle($salma, $group->id, $child->id);
        },
    ];

    $results = waitRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'accept' ? 'remove' : 'accept']);

    $removed = waitRaceValue($this->a, 'SELECT deleted_at FROM persons WHERE id = ?', [$child->id]) !== null;
    expect($results)->toBe($goesFirst === 'accept' ? ['ok', 'not_found'] : ['ok', 'request_cancelled'])
        ->and(waitRaceState($this->a, $request)[0])->toBe($goesFirst === 'accept' ? 'switched_off' : 'cancelled')
        ->and($removed)->toBe($goesFirst === 'remove');
})->with(['accept', 'remove'])->with(WAIT_RACE_LEVELS);

it('an accept against a sign-in that is finishing: no session and no token is left alive', function (string $goesFirst, string $isolation): void {
    [$user, $person] = waitRacePatient();
    $request = waitRaceAsked($user, $person);
    $ticket = waitRaceTicket($user);
    $moves = [
        'accept' => waitRaceAccept(waitRaceAdmin(), $request, $user),
        'sign in' => fn (): string => app(SignInFlow::class)->continueAfterGate(Surface::PatientApp, $ticket,
            DeviceInfo::fromRequest(Request::create('/api/v1/auth/pin/verify', 'POST', [], [], [], ['HTTP_USER_AGENT' => 'Dorodi/1.0 Android']), Surface::PatientApp), SignInStep::GateConsent)->step->value,
    ];

    $results = waitRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'accept' ? 'sign in' : 'accept']);

    expect($results)->toBe($goesFirst === 'accept' ? ['ok', 'ticket_invalid'] : [SignInStep::SignedIn->value, 'ok'])
        ->and(waitRaceState($this->a, $request))->toBe(['switched_off', 'closed'])
        ->and(waitRaceCount($this->a, 'device_sessions', 'user_id = ? AND revoked_at IS NULL', [$user->id]))->toBe(0)
        ->and(waitRaceCount($this->a, 'personal_access_tokens', 'tokenable_id = ?', [$user->id]))->toBe(0);
})->with(['accept', 'sign in'])->with(WAIT_RACE_LEVELS);

it('a staff lock against "Keep": a locked account is not opened, and one that came back is locked as any other', function (string $goesFirst, string $isolation): void {
    [$user, $person] = waitRacePatient();
    $request = waitRaceOff($user, $person);
    $ticket = waitRaceTicket($user);
    $admin = waitRaceAdmin();
    $moves = [
        'lock' => fn () => app(LockAccount::class)->handle($admin, $user->id, 'Reported a stolen phone'),
        'keep' => fn () => app(KeepAccount::class)->handle(Surface::PatientApp, $ticket, [], [], 'bn'),
    ];

    $results = waitRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'lock' ? 'keep' : 'lock']);

    // The lock spends the ticket, so the press finds it used.
    expect($results)->toBe($goesFirst === 'lock' ? ['ok', 'ticket_used'] : ['ok', 'ok'])
        ->and(waitRaceState($this->a, $request))->toBe($goesFirst === 'lock' ? ['switched_off', 'locked'] : ['cancelled', 'locked']);
})->with(['lock', 'keep'])->with(WAIT_RACE_LEVELS);

it('a staff unlock against "Keep": the unlock gives the wait back, and no old ticket opens the account', function (string $goesFirst, string $isolation): void {
    [$user, $person] = waitRacePatient();
    $request = waitRaceOff($user, $person);
    waitRaceCommitted(fn () => DB::table('users')->where('id', $user->id)->update(['status' => 'locked']));
    $ticket = waitRaceTicket($user);
    $admin = waitRaceAdmin();
    $keep = function () use ($ticket): string {
        try {
            app(KeepAccount::class)->handle(Surface::PatientApp, $ticket, [], [], 'bn');
        } catch (AuthProblem|CodeProblem) {
            return 'refused';
        }

        return 'kept';
    };
    $moves = ['unlock' => fn () => app(UnlockAccount::class)->handle($admin, $user->id, 'The owner proved who they are'), 'keep' => $keep];

    $results = waitRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'unlock' ? 'keep' : 'unlock']);

    expect($results)->toBe($goesFirst === 'unlock' ? ['ok', 'refused'] : ['refused', 'ok'])
        ->and(waitRaceState($this->a, $request))->toBe(['switched_off', 'closed']);
})->with(['unlock', 'keep'])->with(WAIT_RACE_LEVELS);

it('an undo by an admin against "Keep": the first one stands and the other changes nothing', function (string $whose, string $goesFirst, string $isolation): void {
    if ($whose === 'an adult') {
        [$user, $person] = waitRacePatient();
        $request = waitRaceOff($user, $person);
        $ticket = waitRaceTicket($user);
        $keep = fn () => app(KeepAccount::class)->handle(Surface::PatientApp, $ticket, [], [], 'bn');
    } else {
        ['salma' => $salma, 'karim' => $karim, 'child' => $child] = waitRaceFamily();
        $request = waitRaceOff($karim, $child);
        $keep = fn () => app(KeepDependant::class)->handle($salma, $request->id);
    }
    $admin = waitRaceAdmin();
    $moves = ['undo' => fn () => app(UndoDeletionAccept::class)->handle($admin, $request->id, 'Accepted for the wrong person'), 'keep' => $keep];

    $results = waitRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'undo' ? 'keep' : 'undo']);

    expect($results)->toBe(['ok', $goesFirst === 'keep' ? 'request_cancelled' : ($whose === 'an adult' ? 'ticket_invalid' : 'request_step_not_open')])
        ->and(waitRaceState($this->a, $request))->toBe([$goesFirst === 'keep' ? 'cancelled' : 'in_progress', $whose === 'an adult' ? 'active' : null])
        ->and(waitRaceCount($this->a, 'audit_logs', "subject_id = ? AND action IN ('deletion.kept', 'deletion.accept_undone')", [$request->id]))->toBe(1);
})->with(['an adult', 'a child'])->with(['undo', 'keep'])->with(WAIT_RACE_LEVELS);

/* Against the way back of a wrong number move, a support number move that opens, and an invitation (review RW8F1, test gaps). */

/** A committed photo and the queued half of one submit for this account. */
function waitRaceMoveJob(string $userId, string $old, string $new, bool $returns = false): Closure
{
    $evidence = waitRaceCommitted(fn (): string => PhoneChangeEvidence::factory()->create()->id);

    return fn () => app()->call([new OpenSupportNumberMoveJob($evidence, $userId, $old, $new, true, true, $returns), 'handle']);
}

/**
 * The number of $user was moved away by mistake, a stranger was let into the family since, the link of the old number locked
 * the account, and its holder's request back is checked and old enough: the approval, ready to run.
 *
 * @return array{0: Closure, 1: User, 2: Person} the approval, the stranger and their person
 */
function waitRaceWayBack(User $user, FamilyGroup $group): array
{
    config(['app.url' => 'https://dorodi.test']);
    $old = (string) $user->phone_enc;
    waitRaceCommitted(fn () => MoveFixtures::wrongMove($user));
    [$stranger, $person] = waitRacePatient();
    waitRaceCommitted(function () use ($group, $user, $stranger, $person): void {
        $at = CarbonImmutable::now()->subMinutes(30);
        AccountInvitation::factory()->create(['family_group_id' => $group->id, 'invited_by' => $user->id, 'phone_hash' => $stranger->phone_hash, 'status' => 'accepted',
            'accepted_user_id' => $stranger->id, 'responded_at' => $at, 'created_at' => $at, 'expires_at' => $at->addDays(7)]);
        FamilyMember::factory()->adult()->create(['family_group_id' => $group->id, 'person_id' => $person->id, 'joined_at' => $at]);
        app(SyncPatientSideRoles::class)->handle($stranger);
    });
    waitRaceCommitted(waitRaceMoveJob($user->id, $old, $old, returns: true));
    $id = (string) waitRaceValue(test()->a, 'SELECT id FROM phone_change_requests WHERE user_id = ? AND returns', [$user->id]);
    // The queue of this file stands still: the warning leaves and is written on the request here, or the wait before an approval never begins.
    waitRaceCommitted(function () use ($id): void {
        app()->call([new SendMessage((string) app(Outbox::class)->lastAbout(new MessageAbout('phone_move', $id))?->id), 'handle']);
        app()->call([new NoteOwnerWarnedJob($id), 'handle']);
    });
    $checker = waitRaceCommitted(fn (): User => AccessFixtures::staff(['OPS'], 'Ops Checker'));
    waitRaceCommitted(fn () => MoveFixtures::check($checker, $id));
    waitRaceCommitted(fn () => MoveFixtures::age($id, 72));
    $approver = waitRaceAdmin('Admin Approver');

    return [fn () => MoveFixtures::approve($approver, $id), $stranger, $person];
}

it('an accept, an undo or a keep for a child against the return of the number: what the stranger asked is always taken back', function (string $what, string $goesFirst, string $isolation): void {
    ['salma' => $salma, 'karim' => $karim, 'group' => $group, 'child' => $child] = waitRaceFamily();
    [$approve, $stranger] = waitRaceWayBack($salma, $group);
    $request = $what === 'accept' ? waitRaceAsked($stranger, $child) : waitRaceOff($stranger, $child);
    $admin = waitRaceAdmin();
    $step = match ($what) {
        'accept' => waitRaceAccept($admin, $request, $stranger),
        'undo' => fn () => app(UndoDeletionAccept::class)->handle($admin, $request->id, 'Accepted for the wrong person'),
        'keep' => fn () => app(KeepDependant::class)->handle($karim, $request->id),
    };

    $results = $goesFirst === 'the return' ? waitRaceInTurn($isolation, $approve, $step) : waitRaceInTurn($isolation, $step, $approve);

    expect($results)->toBe($goesFirst === 'the return' ? ['ok', $what === 'keep' ? 'data_request_closed' : 'request_cancelled'] : ['ok', 'ok'])
        ->and(waitRaceState($this->a, $request)[0])->toBe('cancelled')
        ->and(waitRaceValue($this->a, 'SELECT status FROM users WHERE id = ?', [$salma->id]))->toBe('active')
        ->and(waitRaceCount($this->a, 'family_members', 'family_group_id = ? AND left_at IS NULL', [$group->id]))->toBe(3);
})->with(['accept', 'undo', 'keep'])->with(['the step', 'the return'])->with(WAIT_RACE_LEVELS);

it('an undo of the owner\'s own accept against the return of the number that takes it back too: once, and the account is open', function (string $goesFirst, string $isolation): void {
    [$salma, $holder] = waitRacePatient();
    $group = waitRaceCommitted(function () use ($holder): FamilyGroup {
        $group = FamilyGroup::factory()->create(['max_members_snapshot' => 6]);
        FamilyMember::factory()->holder()->create(['family_group_id' => $group->id, 'person_id' => $holder->id]);
        FamilyMember::factory()->dependant()->create(['family_group_id' => $group->id, 'person_id' => Person::factory()->dependant()->create()->id]);

        return $group->refresh();
    });
    [$approve] = waitRaceWayBack($salma, $group);
    // Asked before the move, accepted when the stranger was the other adult. The account is locked, so the login only keeps the time.
    $request = waitRaceOff($salma, $holder);
    waitRaceCommitted(fn () => DB::table('data_rights_requests')->where('id', $request->id)->update(['created_at' => CarbonImmutable::now()->subDays(10)]));
    $admin = waitRaceAdmin();
    $undo = fn () => app(UndoDeletionAccept::class)->handle($admin, $request->id, 'Accepted for the wrong person');

    $results = $goesFirst === 'the return' ? waitRaceInTurn($isolation, $approve, $undo) : waitRaceInTurn($isolation, $undo, $approve);

    expect($results)->toBe($goesFirst === 'the return' ? ['ok', 'request_step_not_open'] : ['ok', 'ok'])
        ->and(waitRaceState($this->a, $request))->toBe(['in_progress', 'active'])
        ->and(waitRaceCount($this->a, 'audit_logs', "subject_id = ? AND action = 'deletion.accept_undone'", [$request->id]))->toBe(1);
})->with(['the undo', 'the return'])->with(WAIT_RACE_LEVELS);

it('an accept, an undo or a keep against a support number move that opens: nobody is accepted while one is open', function (string $what, string $goesFirst, string $isolation): void {
    config(['app.url' => 'https://dorodi.test']);
    [$user, $person] = waitRacePatient();
    $request = $what === 'accept' ? waitRaceAsked($user, $person) : waitRaceOff($user, $person);
    $ticket = $what === 'keep' ? waitRaceTicket($user) : '';
    $job = waitRaceMoveJob($user->id, (string) $user->phone_enc, '+88018'.random_int(10000000, 99999999));
    $admin = waitRaceAdmin();
    $step = match ($what) {
        'accept' => waitRaceAccept($admin, $request, $user),
        'undo' => fn () => app(UndoDeletionAccept::class)->handle($admin, $request->id, 'Accepted for the wrong person'),
        'keep' => fn () => app(KeepAccount::class)->handle(Surface::PatientApp, $ticket, [], [], 'bn'),
    };

    $results = $goesFirst === 'the move' ? waitRaceInTurn($isolation, $job, $step) : waitRaceInTurn($isolation, $step, $job);

    $refused = $what === 'accept' && $goesFirst === 'the move';
    expect($results)->toBe(['ok', $refused ? 'number_move_open' : 'ok'])
        ->and(waitRaceState($this->a, $request))->toBe(match ($what) {
            'accept' => $refused ? ['in_progress', 'active'] : ['switched_off', 'closed'],
            'undo' => ['in_progress', 'active'],
            'keep' => ['cancelled', 'active'],
        })
        ->and(waitRaceCount($this->a, 'phone_change_requests', "user_id = ? AND status = 'pending'", [$user->id]))->toBe(1);
})->with(['accept', 'undo', 'keep'])->with(['the step', 'the move'])->with(WAIT_RACE_LEVELS);

it('an accept, an undo or a keep of the inviter against the guest who joins: nobody comes in on the word of somebody who is off', function (string $what, string $goesFirst, string $isolation): void {
    ['salma' => $salma, 'holder' => $holder, 'group' => $group] = waitRaceFamily();
    [$guest, $guestPerson] = waitRacePatient();
    $invitation = waitRaceCommitted(function () use ($guest, $salma, $group): AccountInvitation {
        $id = (string) Str::uuid7();

        return AccountInvitation::factory()->create(['id' => $id, 'family_group_id' => $group->id, 'invited_by' => $salma->id, 'phone_hash' => $guest->phone_hash,
            'phone_last3' => substr((string) $guest->phone_enc, -3), 'invite_code_hash' => InviteCodeMac::of($id, '123456')]);
    });
    $request = $what === 'accept' ? waitRaceAsked($salma, $holder) : waitRaceOff($salma, $holder);
    $ticket = $what === 'keep' ? waitRaceTicket($salma) : '';
    $admin = waitRaceAdmin();
    $step = match ($what) {
        'accept' => waitRaceAccept($admin, $request, $salma),
        'undo' => fn () => app(UndoDeletionAccept::class)->handle($admin, $request->id, 'Accepted for the wrong person'),
        'keep' => fn () => app(KeepAccount::class)->handle(Surface::PatientApp, $ticket, [], [], 'bn'),
    };
    // Answers its refusal in place of throwing it, so its turn ends when it goes first.
    $join = function () use ($guest, $invitation): string {
        app()->instance(PermissionLookup::class, new class implements PermissionLookup
        {
            public function permissionsFor(User $user): array
            {
                return [AccountPermissions::ACTING_FOR, AccountPermissions::FAMILY];
            }
        });
        try {
            app(AcceptInvitation::class)->handle($guest, $invitation->id, '123456', ['family_membership' => true], ['family_membership' => 1]);
        } catch (AccountsProblem $problem) {
            return $problem->problem;
        }

        return 'ok';
    };

    $results = $goesFirst === 'the guest' ? waitRaceInTurn($isolation, $join, $step) : waitRaceInTurn($isolation, $step, $join);

    // Off at the moment the guest stands under the locks: no family. On: in.
    $in = ($what === 'accept') === ($goesFirst === 'the guest');
    expect($results)->toBe($goesFirst === 'the guest' ? [$in ? 'ok' : 'invitation_ended', 'ok'] : ['ok', $in ? 'ok' : 'invitation_ended'])
        ->and(waitRaceState($this->a, $request))->toBe(match ($what) {
            'accept' => ['switched_off', 'closed'],
            'undo' => ['in_progress', 'active'],
            'keep' => ['cancelled', 'active'],
        })
        ->and(waitRaceCount($this->a, 'family_members', 'person_id = ? AND left_at IS NULL', [$guestPerson->id]))->toBe($in ? 1 : 0);
})->with(['accept', 'undo', 'keep'])->with(['the step', 'the guest'])->with(WAIT_RACE_LEVELS);
