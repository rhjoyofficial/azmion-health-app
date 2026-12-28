<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Crypto\BlindIndex;
use App\Core\Notify\LateRows;
use App\Core\Notify\MessageDelivery;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Models\ScheduledNotification;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Actions\Caregivers\EndCaregiverLink;
use App\Modules\Accounts\Actions\DataRights\KeepAccount;
use App\Modules\Accounts\Actions\DataRights\KeepDependant;
use App\Modules\Accounts\Actions\DataRights\PlaceLegalHold;
use App\Modules\Accounts\Actions\DataRights\RunDeletion;
use App\Modules\Accounts\Actions\Family\LeaveFamily;
use App\Modules\Accounts\Actions\FreezeFromLink;
use App\Modules\Accounts\Actions\Support\SyncPatientSideRoles;
use App\Modules\Accounts\Jobs\ExpireCaregiverLinksJob;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\TicketKind;
use Carbon\CarbonImmutable;
use Database\Seeders\Accounts\ConsentDocumentSeeder;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\RaceTurn;
use Tests\Support\RightsFixtures;

/*
 * The races of WP-08 group F against the end of a deletion (plan-WP-08 decision 33, "Lock order"): the real RunDeletion
 * and the real other Action in forked children, one after the other's write (RaceTurn), at both isolation levels, with real
 * commits. The one that goes first holds its transaction open for a moment, so a green run needs the second one to wait
 * for it; what the first one wrote and had not committed is what the second must act on. The pattern and the cleanup are
 * those of AccountsD1RaceTest (copied, not called: a parallel process may not have loaded that file). Prefix: eraseRace.
 */

const ERASE_RACE_LEVELS = ['READ COMMITTED', 'REPEATABLE READ'];
const ERASE_RACE_CHILD = 'erase_race_child';

function eraseRacePdo(string $name): PDO
{
    config(["database.connections.{$name}" => config('database.connections.'.config('database.default'))]);
    DB::purge($name);
    $pdo = DB::connection($name)->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

/** @param  list<mixed>  $params */
function eraseRaceValue(PDO $pdo, string $sql, array $params = []): mixed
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
function eraseRaceCommitted(Closure $make): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('erase_race');
    try {
        return DB::connection('erase_race')->transaction($make);
    } finally {
        DB::setDefaultConnection($default);
    }
}

function eraseRaceCleanup(PDO $pdo, string $marker, bool $definitions): void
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
    // A doctor has a random id, so the marker finds them by their login.
    $pdo->prepare('DELETE FROM doctors WHERE user_id >= ?::uuid')->execute([$marker]);
    if ($definitions) {
        $pdo->exec('DELETE FROM setting_definitions');
    }
    $pdo->exec('SET session_replication_role = DEFAULT');
}

/** The child side: never returns. Keeps every inherited PDO alive (closing one would end the parent's session). */
function eraseRaceChild(mixed $socket, Closure $work): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $result = 'error: no result';
    try {
        DB::setDefaultConnection(ERASE_RACE_CHILD);
        DB::connection(ERASE_RACE_CHILD)->statement("SET lock_timeout = '10s'");
        // Loading the classes takes longer than the first child waits: before the turn, not inside it.
        array_map(app(...), [RunDeletion::class, PlaceLegalHold::class, FreezeFromLink::class, EndCaregiverLink::class, LeaveFamily::class, KeepAccount::class, KeepDependant::class]);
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
        } catch (AccountsProblem|AuthProblem $problem) {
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
function eraseRaceInTurn(string $isolation, Closure $first, Closure $second): array
{
    $config = config('database.connections.'.config('database.default'));
    $config['isolation_level'] = strtolower($isolation);
    config(['database.connections.'.ERASE_RACE_CHILD => $config]);
    $turn = RaceTurn::path();
    $works = [
        fn () => DB::transaction(function () use ($first, $turn): mixed {
            $answer = $first();
            RaceTurn::signal($turn);
            usleep(400_000);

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
            throw new RuntimeException('eraseRaceInTurn: no child');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            eraseRaceChild($pair[1], $work);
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

/** A committed patient with a login. @return array{0: User, 1: Person} */
function eraseRacePatient(string $name = 'Rahima Begum'): array
{
    return eraseRaceCommitted(function () use ($name): array {
        $phone = '+88017'.random_int(10000000, 99999999);
        $user = User::factory()->create(['phone_enc' => $phone, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $phone)]);

        return [$user->refresh(), Person::factory()->create(['user_id' => $user->id, 'display_name' => $name])];
    });
}

/** A committed family: the first one holds it, the others are adults who manage. @param list<Person> $adults */
function eraseRaceFamily(Person $holder, array $adults = [], bool $withChild = false): FamilyGroup
{
    return eraseRaceCommitted(function () use ($holder, $adults, $withChild): FamilyGroup {
        $group = FamilyGroup::factory()->create(['max_members_snapshot' => 6]);
        FamilyMember::factory()->holder()->create(['family_group_id' => $group->id, 'person_id' => $holder->id]);
        foreach ($adults as $adult) {
            FamilyMember::factory()->adult()->create(['family_group_id' => $group->id, 'person_id' => $adult->id]);
        }
        if ($withChild) {
            $child = Person::factory()->dependant()->create(['display_name' => 'Tuni']);
            FamilyMember::factory()->dependant()->create(['family_group_id' => $group->id, 'person_id' => $child->id]);
        }
        foreach ([$holder, ...$adults] as $person) {
            app(SyncPatientSideRoles::class)->handle(User::query()->findOrFail($person->user_id));
        }

        return $group->refresh();
    });
}

/** Commits the deletions of these people as due now: the clock of the test moves once, for all of them. @return list<DataRightsRequest> */
function eraseRaceDue(TestClock $clock, Person ...$people): array
{
    $requests = eraseRaceCommitted(fn (): array => array_map(fn (Person $person): DataRightsRequest => DeletionFixtures::off($person), $people));
    $clock->advance('53 days');
    eraseRaceCommitted(function () use ($requests, $clock): void {
        foreach ($requests as $request) {
            $request->forceFill(['last_notice_at' => $clock->now(), 'last_notice_to' => [$request->requested_by]])->save();
        }
    });
    $clock->advance('8 days');

    return $requests;
}

/** The run in a child: a deletion that did not happen is as quiet as one that did, so the word comes from the row. */
function eraseRaceRun(DataRightsRequest $request): Closure
{
    return function () use ($request): string {
        app(RunDeletion::class)->handle($request->id);
        $row = DataRightsRequest::query()->findOrFail($request->id);

        return $row->status === 'done' ? 'erased' : ($row->stopped_by ?? ($row->last_notice_at === null ? 'notice taken back' : $row->status));
    };
}

/** @return array{erased: bool, status: string, login: string|null, logs: int} what is committed */
function eraseRaceEnd(PDO $pdo, DataRightsRequest $request): array
{
    return [
        'erased' => eraseRaceValue($pdo, 'SELECT erased_at FROM persons WHERE id = ?', [$request->person_id]) !== null,
        'status' => (string) eraseRaceValue($pdo, 'SELECT status FROM data_rights_requests WHERE id = ?', [$request->id]),
        'login' => eraseRaceValue($pdo, 'SELECT u.status FROM persons p LEFT JOIN users u ON u.id = p.user_id WHERE p.id = ?', [$request->person_id]) ?: null,
        'logs' => (int) eraseRaceValue($pdo, "SELECT count(*) FROM deletion_logs WHERE person_id = ? AND data_type = 'persons'", [$request->person_id]),
    ];
}

const ERASE_RACE_GONE = ['erased' => true, 'status' => 'done', 'login' => 'erased', 'logs' => 1];

beforeEach(function (): void {
    // The marker first, then the clock frozen at the next whole second, so every id made from here sorts after the marker.
    $this->marker = (string) Str::uuid7();
    $this->clock = TestClock::install(CarbonImmutable::now('UTC')->addSecond()->startOfSecond()->format('Y-m-d H:i:s'));
    $this->a = eraseRacePdo('erase_race');
    $pdo = $this->a;
    $marker = $this->marker;
    $definitions = (int) eraseRaceValue($pdo, 'SELECT count(*) FROM setting_definitions') === 0;
    // After the test's own transaction has rolled back, so nothing it holds is in the way.
    $this->beforeApplicationDestroyed(fn () => eraseRaceCleanup($pdo, $marker, $definitions));
    eraseRaceCommitted(function () use ($definitions): void {
        if ($definitions) {
            (new SettingDefinitionSeeder)->run();
        }
        (new PermissionCatalogueSeeder)->run();
        (new NotificationTemplateSeeder)->run();
        // The end of a caregiver link and keeping an account write a consent row, on the published text.
        (new ConsentDocumentSeeder)->run();
    });
    DeletionFixtures::everythingIsBuilt();
    Queue::fake();
});

afterEach(function (): void {
    RightsFixtures::cleanFiles();
});

it('a legal hold against the run: the hold that comes first stops it, the one that comes second is refused', function (string $on, string $goesFirst, string $isolation): void {
    [, $person] = eraseRacePatient();
    $admin = eraseRaceCommitted(fn (): User => AccessFixtures::staff(['ADM'], 'Admin One'));
    $subject = $on === 'person' ? $person->id : eraseRaceCommitted(fn (): string => (string) Consult::factory()->create(['booking_id' => Booking::factory()->create(['person_id' => $person->id, 'status' => 'completed'])->id])->id);
    [$request] = eraseRaceDue($this->clock, $person);
    $moves = [
        'hold' => fn () => app(PlaceLegalHold::class)->handle($admin, $on, $subject, 'Court order 12 of 2027, Barguna'),
        'run' => eraseRaceRun($request),
    ];

    $results = eraseRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'hold' ? 'run' : 'hold']);

    expect($results)->toBe($goesFirst === 'hold' ? ['ok', 'legal_hold'] : ['erased', 'hold_subject_erased'])
        ->and(eraseRaceEnd($this->a, $request))->toBe($goesFirst === 'run' ? ERASE_RACE_GONE
            : ['erased' => false, 'status' => 'switched_off', 'login' => 'closed', 'logs' => 0])
        ->and((int) eraseRaceValue($this->a, 'SELECT count(*) FROM legal_holds WHERE person_id = ? OR consult_id = ?', [$subject, $subject]))->toBe($goesFirst === 'hold' ? 1 : 0);
})->with(['person', 'consult'])->with(['hold', 'run'])->with(ERASE_RACE_LEVELS);

it('"this was not me" against the run: a login that is locked in time is not erased, an erased one stays erased', function (string $goesFirst, string $isolation): void {
    [$user, $person] = eraseRacePatient();
    [$request] = eraseRaceDue($this->clock, $person);
    $link = eraseRaceCommitted(fn (): string => app(IssueTicket::class)->handle(TicketKind::Freeze, Surface::PatientWeb, (string) $user->phone_hash, 'patient', $user->id)->ticket);
    $moves = ['freeze' => fn () => app(FreezeFromLink::class)->handle($link), 'run' => eraseRaceRun($request)];

    $results = eraseRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'freeze' ? 'run' : 'freeze']);

    expect($results)->toBe($goesFirst === 'freeze' ? ['ok', 'notice taken back'] : ['erased', 'ticket_invalid'])
        ->and(eraseRaceEnd($this->a, $request))->toBe($goesFirst === 'run' ? ERASE_RACE_GONE
            : ['erased' => false, 'status' => 'switched_off', 'login' => 'locked', 'logs' => 0]);
})->with(['freeze', 'run'])->with(ERASE_RACE_LEVELS);

it('the end of a caregiver link against the run: the link is ended once, by the one who came first', function (string $how, string $goesFirst, string $isolation): void {
    [$user, $person] = eraseRacePatient();
    $nurse = eraseRaceCommitted(fn (): User => RightsFixtures::caregiver($person));
    [$request] = eraseRaceDue($this->clock, $person);
    $link = CaregiverLink::on('erase_race')->where('person_id', $person->id)->sole();
    if ($how === 'its date') {
        eraseRaceCommitted(fn () => DB::table('caregiver_links')->where('id', $link->id)->update(['valid_until' => $this->clock->now()->subHour()]));
    }
    $moves = [
        'end' => $how === 'its date'
            ? fn () => app()->call([new ExpireCaregiverLinksJob, 'handle'])
            : function () use ($nurse, $link): void {
                auth()->setUser($nurse);
                app(EndCaregiverLink::class)->handle($nurse, $link->id);
            },
        'run' => eraseRaceRun($request),
    ];

    $results = eraseRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'end' ? 'run' : 'end']);

    $firstWord = $how === 'its date' ? 'expired' : 'revoked';
    expect($results)->toBe($goesFirst === 'end' ? ['ok', 'erased'] : ['erased', $how === 'its date' ? 'ok' : 'not_found'])
        ->and(eraseRaceEnd($this->a, $request))->toBe(ERASE_RACE_GONE)
        ->and(eraseRaceValue($this->a, 'SELECT status FROM caregiver_links WHERE id = ?', [$link->id]))->toBe($goesFirst === 'end' ? $firstWord : 'revoked')
        ->and((int) eraseRaceValue($this->a, "SELECT count(*) FROM audit_logs WHERE subject_id = ? AND action IN ('caregiver_link.ended', 'caregiver_link.expired')", [$link->id]))->toBe(1)
        ->and((int) eraseRaceValue($this->a, 'SELECT count(*) FROM access_grants WHERE revoked_at IS NULL AND (person_id = ? OR grantee_id = ?)', [$person->id, $user->id]))->toBe(0);
})->with(['by the caregiver', 'its date'])->with(['end', 'run'])->with(ERASE_RACE_LEVELS);

it('two runs of one request: the person is erased once', function (string $isolation): void {
    [, $person] = eraseRacePatient();
    [$request] = eraseRaceDue($this->clock, $person);

    $results = eraseRaceInTurn($isolation, eraseRaceRun($request), eraseRaceRun($request));

    expect($results)->toBe(['erased', 'erased'])
        ->and(eraseRaceEnd($this->a, $request))->toBe(ERASE_RACE_GONE)
        ->and((int) eraseRaceValue($this->a, "SELECT count(*) FROM audit_logs WHERE subject_id = ? AND action = 'deletion.erased'", [$request->id]))->toBe(1)
        ->and((int) eraseRaceValue($this->a, 'SELECT count(DISTINCT job_run_id) FROM deletion_logs WHERE person_id = ?', [$person->id]))->toBe(1);
})->with(ERASE_RACE_LEVELS);

it('the heir who leaves against the run: a family is never handed to someone who is gone', function (string $isolation): void {
    [, $person] = eraseRacePatient();
    [$heir, $heirPerson] = eraseRacePatient('Karim Ali');
    $group = eraseRaceFamily($person, [$heirPerson]);
    [$request] = eraseRaceDue($this->clock, $person);

    $results = eraseRaceInTurn($isolation, fn () => app(LeaveFamily::class)->handle($heir, $group->id), eraseRaceRun($request));

    expect($results)->toBe(['ok', 'erased'])
        ->and(eraseRaceEnd($this->a, $request))->toBe(ERASE_RACE_GONE)
        ->and((string) eraseRaceValue($this->a, 'SELECT holder_user_id FROM family_groups WHERE id = ?', [$group->id]))->toBe($person->user_id);
})->with(ERASE_RACE_LEVELS);

it('a couple deleted in the same minute: the family is not handed to the one who is being erased', function (string $isolation): void {
    [, $holder] = eraseRacePatient();
    [, $other] = eraseRacePatient('Karim Ali');
    $group = eraseRaceFamily($holder, [$other]);
    [$first, $second] = eraseRaceDue($this->clock, $other, $holder);

    $results = eraseRaceInTurn($isolation, eraseRaceRun($first), eraseRaceRun($second));

    expect($results)->toBe(['erased', 'erased'])
        ->and(eraseRaceEnd($this->a, $first))->toBe(ERASE_RACE_GONE)
        ->and(eraseRaceEnd($this->a, $second))->toBe(ERASE_RACE_GONE)
        ->and((int) eraseRaceValue($this->a, 'SELECT count(*) FROM family_members WHERE family_group_id = ? AND left_at IS NULL', [$group->id]))->toBe(0);
})->with(ERASE_RACE_LEVELS);

/** Part F1 builds keeping a record; until its merge these two are skipped and the lead runs them there. */
function eraseRaceKeepIsBuilt(string $action): bool
{
    return ! str_contains((string) file_get_contents((string) (new ReflectionClass($action))->getFileName()), 'is not built yet');
}

it('keep against the run: a person kept in time is not erased, an erased one cannot be kept', function (string $goesFirst, string $isolation): void {
    [$user, $person] = eraseRacePatient();
    [$request] = eraseRaceDue($this->clock, $person);
    $ticket = eraseRaceCommitted(fn (): string => app(IssueTicket::class)->handle(TicketKind::SecondStep, Surface::PatientApp, (string) $user->phone_hash, 'patient', $user->id,
        state: ['stage' => 'gates', 'second_step' => true])->ticket);
    // The fixture person never agreed to anything, so every box is ticked with the version that is published.
    $versions = DB::table('consent_documents')->where('status', 'published')->whereNotNull('signup_tick')->pluck('version', 'key')->map(fn ($version): int => (int) $version)->all();
    $moves = [
        'keep' => function () use ($ticket, $versions): string {
            app(KeepAccount::class)->handle(Surface::PatientApp, $ticket, array_fill_keys(array_keys($versions), true), $versions, 'bn');

            return 'kept';
        },
        'run' => eraseRaceRun($request),
    ];

    $results = eraseRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'keep' ? 'run' : 'keep']);

    expect($results[0])->toBe($goesFirst === 'keep' ? 'kept' : 'erased')
        ->and($results[1])->not->toBe($goesFirst === 'keep' ? 'erased' : 'kept')
        ->and($results[1])->not->toStartWith('error')
        ->and(eraseRaceEnd($this->a, $request))->toBe($goesFirst === 'run' ? ERASE_RACE_GONE
            : ['erased' => false, 'status' => 'cancelled', 'login' => 'active', 'logs' => 0]);
})->with(['keep', 'run'])->with(ERASE_RACE_LEVELS)->skip(fn (): bool => ! eraseRaceKeepIsBuilt(KeepAccount::class), 'part F1 builds KeepAccount');

it('keep of a child against the run: a child kept in time is not erased, an erased one cannot be kept', function (string $goesFirst, string $isolation): void {
    [$user, $person] = eraseRacePatient();
    $group = eraseRaceFamily($person, withChild: true);
    $child = Person::on('erase_race')->findOrFail(eraseRaceValue($this->a, "SELECT person_id FROM family_members WHERE family_group_id = ? AND member_role = 'dependant'", [$group->id]));
    $request = eraseRaceCommitted(fn (): DataRightsRequest => ErasureFixtures::due($this->clock, $child, $user));
    $moves = [
        'keep' => function () use ($user, $request): string {
            auth()->setUser($user);
            app(KeepDependant::class)->handle($user, $request->id);

            return 'kept';
        },
        'run' => eraseRaceRun($request),
    ];

    $results = eraseRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'keep' ? 'run' : 'keep']);

    expect($results[0])->toBe($goesFirst === 'keep' ? 'kept' : 'erased')
        ->and($results[1])->not->toBe($goesFirst === 'keep' ? 'erased' : 'kept')
        ->and($results[1])->not->toStartWith('error')
        ->and(eraseRaceEnd($this->a, $request))->toBe($goesFirst === 'run' ? [...ERASE_RACE_GONE, 'login' => null]
            : ['erased' => false, 'status' => 'cancelled', 'login' => null, 'logs' => 0]);
})->with(['keep', 'run'])->with(ERASE_RACE_LEVELS)->skip(fn (): bool => ! eraseRaceKeepIsBuilt(KeepDependant::class), 'part F1 builds KeepDependant');

it('what is written to a parent about a child while the child is erased goes afterwards, and the parent stays (plan-WP-15 decision 9)', function (bool $workerComes, string $isolation): void {
    [$user, $holder] = eraseRacePatient('Karim Ali');
    $group = eraseRaceFamily($holder, withChild: true);
    $child = Person::on('erase_race')->findOrFail(FamilyMember::on('erase_race')->where('family_group_id', $group->id)->where('member_role', 'dependant')->value('person_id'));
    $request = eraseRaceCommitted(fn (): DataRightsRequest => ErasureFixtures::due($this->clock, $child, $user));
    [$message, $notice] = [(string) Str::uuid7(), (string) Str::uuid7()];
    $write = function () use ($user, $child, $message, $notice): void {
        DB::transaction(function () use ($user, $child, $message, $notice): void {
            MessageLog::factory()->create(['id' => $message, 'user_id' => $user->id, 'person_id' => $child->id, 'template_key' => 'test.message', 'body_enc' => 'About Tuni.',
                'to_hash' => null, 'to_masked' => null, 'provider' => null, 'status' => 'queued', 'due_at' => now()]);
            DB::table('notifications')->insert(['id' => $notice, 'user_id' => $user->id, 'person_id' => $child->id, 'template_key' => 'test.message', 'template_version' => 1,
                'channels' => '{in_app}', 'title' => 'Tuni', 'body_enc' => 'x', 'data' => '{}', 'created_at' => now()]);
            ScheduledNotification::factory()->create(['user_id' => $user->id, 'person_id' => $child->id]);
        });
    };
    $of = fn (string $table): int => (int) eraseRaceValue($this->a, "SELECT count(*) FROM {$table} WHERE person_id = ?", [$child->id]);

    expect(eraseRaceInTurn($isolation, eraseRaceRun($request), $write))->toBe(['erased', 'ok'])
        // The run had looked already: all three name the child.
        ->and([$of('message_logs'), $of('notifications'), $of('scheduled_notifications')])->toBe([1, 1, 1]);

    if ($workerComes) {
        expect(eraseRaceCommitted(fn () => app(MessageDelivery::class)->take($message)))->toBeNull();
    }
    $night = eraseRaceCommitted(fn (): array => app(LateRows::class)->end());

    expect($night)->toBe(['message_logs' => $workerComes ? 0 : 1, 'notifications' => 1, 'scheduled_notifications' => 1])
        ->and([$of('message_logs'), $of('notifications'), $of('scheduled_notifications')])->toBe([0, 0, 0])
        ->and(eraseRaceValue($this->a, 'SELECT body_enc FROM message_logs WHERE id = ?', [$message]))->toBeNull()
        ->and(eraseRaceValue($this->a, 'SELECT user_id FROM message_logs WHERE id = ?', [$message]))->toBe($user->id);
})->with(['a worker comes' => true, 'only the night comes' => false])->with(ERASE_RACE_LEVELS);
