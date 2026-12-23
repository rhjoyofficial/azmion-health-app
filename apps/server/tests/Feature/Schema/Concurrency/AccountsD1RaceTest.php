<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Crypto\BlindIndex;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Actions\DataRights\CancelDataRequest;
use App\Modules\Accounts\Actions\DataRights\DownloadExport;
use App\Modules\Accounts\Actions\DataRights\MakeDataRequest;
use App\Modules\Accounts\Actions\DataRights\PlaceLegalHold;
use App\Modules\Accounts\Actions\DataRights\ReleaseLegalHold;
use App\Modules\Accounts\Actions\DataRights\TransitionDataRequest;
use App\Modules\Accounts\Actions\Family\LeaveFamily;
use App\Modules\Accounts\Actions\Family\RemoveDependant;
use App\Modules\Accounts\Actions\Family\RemoveFamilyAdult;
use App\Modules\Accounts\Actions\Support\SyncPatientSideRoles;
use App\Modules\Accounts\Jobs\PruneExportsJob;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Foundation\Models\ExportJob;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\RaceTurn;
use Tests\Support\RightsFixtures;

/*
 * The races of WP-08 group D1 (data rights), in a file of its own (the wave rule): the real Actions in forked children,
 * each on its own connection, one after the other's write (RaceTurn), at both isolation levels, with real commits. The
 * pattern and the cleanup are the ones of AccountsRaceTest (copied, not called: a parallel process may not have loaded
 * that file). Helpers carry the prefix rightsRace (Pest helpers are global).
 */

const RIGHTS_RACE_LEVELS = ['READ COMMITTED', 'REPEATABLE READ'];
const RIGHTS_RACE_CHILD = 'rights_race_child';

function rightsRacePdo(string $name): PDO
{
    config(["database.connections.{$name}" => config('database.connections.'.config('database.default'))]);
    DB::purge($name);
    $pdo = DB::connection($name)->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

/** @param  list<mixed>  $params */
function rightsRaceValue(PDO $pdo, string $sql, array $params = []): mixed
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
function rightsRaceCommitted(Closure $make): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('rights_race');
    try {
        return DB::connection('rights_race')->transaction($make);
    } finally {
        DB::setDefaultConnection($default);
    }
}

function rightsRaceCleanup(PDO $pdo, string $marker, bool $definitions): void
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
function rightsRaceChild(mixed $socket, Closure $work): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $result = 'error: no result';
    try {
        DB::setDefaultConnection(RIGHTS_RACE_CHILD);
        DB::connection(RIGHTS_RACE_CHILD)->statement("SET lock_timeout = '10s'");
        // Loading the classes takes longer than the first child waits: before the turn, not inside it.
        array_map(app(...), [MakeDataRequest::class, CancelDataRequest::class, TransitionDataRequest::class, DownloadExport::class, PlaceLegalHold::class, ReleaseLegalHold::class,
            LeaveFamily::class, RemoveFamilyAdult::class, RemoveDependant::class]);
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
        } catch (AccountsProblem $problem) {
            $result = $problem->problem;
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
function rightsRaceInTurn(string $isolation, Closure $first, Closure $second): array
{
    $config = config('database.connections.'.config('database.default'));
    $config['isolation_level'] = strtolower($isolation);
    config(['database.connections.'.RIGHTS_RACE_CHILD => $config]);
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
            throw new RuntimeException('rightsRaceInTurn: no child');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            rightsRaceChild($pair[1], $work);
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
function rightsRacePatient(): array
{
    return rightsRaceCommitted(function (): array {
        $phone = '+88017'.random_int(10000000, 99999999);
        $user = User::factory()->create(['phone_enc' => $phone, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $phone)]);

        return [$user->refresh(), Person::factory()->create(['user_id' => $user->id])];
    });
}

/** A committed request in this status. */
function rightsRaceRequest(User $user, Person $person, string $type, string $status = 'received'): DataRightsRequest
{
    return rightsRaceCommitted(function () use ($user, $person, $type, $status): DataRightsRequest {
        $request = DataRightsRequest::factory()->create(['person_id' => $person->id, 'requested_by' => $user->id, 'type' => $type]);
        if ($status !== 'received') {
            $request->forceFill(['status' => $status])->save();
        }

        return $request;
    });
}

/** A committed ready export with a small stored file, made $daysAgo days ago. @return array{0: DataRightsRequest, 1: ExportJob, 2: StoredFile} */
function rightsRaceExport(User $user, Person $person, int $daysAgo = 0): array
{
    return rightsRaceCommitted(function () use ($user, $person, $daysAgo): array {
        $made = CarbonImmutable::now()->subDays($daysAgo);
        $jobId = (string) Str::uuid7();
        $file = app(FileStore::class)->storeGenerated(ObjectPath::export($jobId), 'a zip', 'application/zip', 'my-data.zip', $person->id, $user->id);
        $job = ExportJob::factory()->create([
            'id' => $jobId, 'person_id' => $person->id, 'requested_by' => $user->id, 'status' => 'ready', 'file_id' => $file->id, 'expires_at' => $made->addDay(), 'created_at' => $made, 'updated_at' => $made,
        ]);
        $request = DataRightsRequest::factory()->create(['person_id' => $person->id, 'requested_by' => $user->id, 'type' => 'export', 'export_job_id' => $job->id]);

        return [$request, $job, $file];
    });
}

/** @param  list<string>  $roles */
function rightsRaceStaff(array $roles, string $name): User
{
    return rightsRaceCommitted(fn (): User => AccessFixtures::staff($roles, $name));
}

beforeEach(function (): void {
    // The marker first, then the clock frozen at the next whole second, so every id made from here sorts after the marker.
    $this->marker = (string) Str::uuid7();
    $this->clock = TestClock::install(CarbonImmutable::now('UTC')->addSecond()->startOfSecond()->format('Y-m-d H:i:s'));
    $this->a = rightsRacePdo('rights_race');
    $pdo = $this->a;
    $marker = $this->marker;
    $definitions = (int) rightsRaceValue($pdo, 'SELECT count(*) FROM setting_definitions') === 0;
    // After the test's own transaction has rolled back, so nothing it holds is in the way.
    $this->beforeApplicationDestroyed(fn () => rightsRaceCleanup($pdo, $marker, $definitions));
    rightsRaceCommitted(function () use ($definitions): void {
        if ($definitions) {
            (new SettingDefinitionSeeder)->run();
        }
        (new PermissionCatalogueSeeder)->run();
        (new NotificationTemplateSeeder)->run();
    });
    Queue::fake();
});

afterEach(function (): void {
    RightsFixtures::cleanFiles();
});

it('two asks for the same data at once: one request, one job, and both callers get it', function (string $type, string $isolation): void {
    [$user, $person] = rightsRacePatient();
    $ask = fn (): string => app(MakeDataRequest::class)->handle($user, $person->id, $type)[0]->id;

    $results = rightsRaceInTurn($isolation, $ask, $ask);

    $id = rightsRaceValue($this->a, 'SELECT id FROM data_rights_requests WHERE person_id = ?', [$person->id]);
    expect($results)->toBe([$id, $id])
        ->and((int) rightsRaceValue($this->a, 'SELECT count(*) FROM data_rights_requests WHERE person_id = ?', [$person->id]))->toBe(1)
        ->and((int) rightsRaceValue($this->a, 'SELECT count(*) FROM export_jobs WHERE person_id = ?', [$person->id]))->toBe($type === 'export' ? 1 : 0);
})->with(['export', 'deletion'])->with(RIGHTS_RACE_LEVELS);

it('a cancel against operations closing the same request: the first one stands, the second is told it is closed', function (string $goesFirst, string $isolation): void {
    [$user, $person] = rightsRacePatient();
    $ops = rightsRaceStaff(['OPS'], 'Ops One');
    $request = rightsRaceRequest($user, $person, 'correction', 'in_progress');
    $moves = [
        'cancel' => fn () => app(CancelDataRequest::class)->handle($user, $request->id),
        'close' => fn () => app(TransitionDataRequest::class)->handle($ops, $request->id, 'done', outcome: 'We corrected it'),
    ];

    $results = rightsRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'cancel' ? 'close' : 'cancel']);

    expect($results)->toBe(['ok', 'data_request_closed'])
        ->and(rightsRaceValue($this->a, 'SELECT status FROM data_rights_requests WHERE id = ?', [$request->id]))->toBe($goesFirst === 'cancel' ? 'cancelled' : 'done')
        ->and((int) rightsRaceValue($this->a, "SELECT count(*) FROM audit_logs WHERE subject_id = ? AND action LIKE 'data_request.%'", [$request->id]))->toBe(1);
})->with(['cancel', 'close'])->with(RIGHTS_RACE_LEVELS);

it('a cancel against the start of a deletion: a cancelled deletion never starts, a started one can still be cancelled', function (string $goesFirst, string $isolation): void {
    [$user, $person] = rightsRacePatient();
    $ops = rightsRaceStaff(['OPS'], 'Ops One');
    $request = rightsRaceRequest($user, $person, 'deletion');
    $moves = [
        'cancel' => fn () => app(CancelDataRequest::class)->handle($user, $request->id),
        'start' => fn () => app(TransitionDataRequest::class)->handle($ops, $request->id, 'in_progress'),
    ];

    $results = rightsRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'cancel' ? 'start' : 'cancel']);

    $told = (int) rightsRaceValue($this->a, "SELECT count(*) FROM notifications WHERE user_id = ? AND template_key = 'accounts.deletion_in_progress'", [$user->id]);
    expect($results)->toBe($goesFirst === 'cancel' ? ['ok', 'data_request_closed'] : ['ok', 'ok'])
        ->and(rightsRaceValue($this->a, 'SELECT status FROM data_rights_requests WHERE id = ?', [$request->id]))->toBe('cancelled')
        ->and($told)->toBe($goesFirst === 'cancel' ? 0 : 1);
})->with(['cancel', 'start'])->with(RIGHTS_RACE_LEVELS);

it('two downloads for the last one left: one passes, and the count never goes over the limit', function (string $isolation): void {
    [$user, $person] = rightsRacePatient();
    [$request, $job] = rightsRaceExport($user, $person);
    $max = 3;
    rightsRaceCommitted(fn () => DB::table('export_jobs')->where('id', $job->id)->update(['download_count' => $max - 1]));
    $download = function () use ($user, $request): void {
        auth()->setUser($user);
        app(DownloadExport::class)->handle($user, $request->id);
    };

    $results = rightsRaceInTurn($isolation, $download, $download);

    expect($results)->toBe(['ok', 'export_gone'])
        ->and((int) rightsRaceValue($this->a, 'SELECT download_count FROM export_jobs WHERE id = ?', [$job->id]))->toBe($max)
        ->and((int) rightsRaceValue($this->a, 'SELECT count(*) FROM access_logs WHERE subject_id = ?', [$request->id]))->toBe(1);
})->with(RIGHTS_RACE_LEVELS);

it('a hold being placed against the prune of the same person\'s export: the file is kept, or gone before the hold stood', function (string $goesFirst, string $isolation): void {
    [$user, $person] = rightsRacePatient();
    $admin = rightsRaceStaff(['ADM'], 'Admin One');
    [, $job, $file] = rightsRaceExport($user, $person, daysAgo: 30);
    $moves = [
        'hold' => fn () => app(PlaceLegalHold::class)->handle($admin, 'person', $person->id, 'Court order 12 of 2027, Barguna'),
        'prune' => function (): string {
            $prune = new PruneExportsJob;
            app()->call([$prune, 'handle']);

            return "deleted {$prune->deleted}, kept {$prune->kept}";
        },
    ];

    $results = rightsRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'hold' ? 'prune' : 'hold']);

    $deleted = rightsRaceValue($this->a, 'SELECT deleted_at FROM files WHERE id = ?', [$file->id]) !== null;
    expect($results)->toBe($goesFirst === 'hold' ? ['ok', 'deleted 0, kept 1'] : ['deleted 1, kept 0', 'ok'])
        ->and($deleted)->toBe($goesFirst === 'prune')
        ->and((int) rightsRaceValue($this->a, 'SELECT count(*) FROM legal_holds WHERE person_id = ?', [$person->id]))->toBe(1)
        ->and((int) rightsRaceValue($this->a, 'SELECT count(*) FROM deletion_logs WHERE record_id = ?', [$job->id]))->toBe($goesFirst === 'prune' ? 1 : 0);
})->with(['hold', 'prune'])->with(RIGHTS_RACE_LEVELS);

it('a hold being placed against an erasure of the same person: it waits, finds the person erased and refuses', function (string $isolation): void {
    [, $person] = rightsRacePatient();
    $admin = rightsRaceStaff(['ADM'], 'Admin One');
    // What an erasure does first and last (group F writes the real one): the person row lock, then erased_at.
    $erase = function () use ($person): void {
        DB::update('UPDATE persons SET updated_at = updated_at WHERE id = ?', [$person->id]);
        DB::update('UPDATE persons SET erased_at = now() WHERE id = ?', [$person->id]);
    };

    $results = rightsRaceInTurn($isolation, $erase, fn () => app(PlaceLegalHold::class)->handle($admin, 'person', $person->id, 'Court order 12 of 2027, Barguna'));

    expect($results)->toBe(['ok', 'hold_subject_erased'])
        ->and((int) rightsRaceValue($this->a, 'SELECT count(*) FROM legal_holds WHERE person_id = ?', [$person->id]))->toBe(0);
})->with(RIGHTS_RACE_LEVELS);

it('two releases of one hold: one stands and is told once, the other hears it is released', function (string $isolation): void {
    [, $person] = rightsRacePatient();
    $admin = rightsRaceStaff(['ADM'], 'Admin One');
    $hold = rightsRaceCommitted(fn (): LegalHold => LegalHold::factory()->create(['person_id' => $person->id, 'placed_by' => $admin->id]));
    $release = fn () => app(ReleaseLegalHold::class)->handle($admin, $hold->id, 'The court lifted the order');

    $results = rightsRaceInTurn($isolation, $release, $release);

    expect($results)->toBe(['ok', 'hold_released'])
        ->and((int) rightsRaceValue($this->a, "SELECT count(*) FROM notifications WHERE user_id = ? AND template_key = 'accounts.legal_hold_released'", [$admin->id]))->toBe(1)
        ->and((int) rightsRaceValue($this->a, "SELECT count(*) FROM audit_logs WHERE subject_id = ? AND action = 'legal_hold.released'", [$hold->id]))->toBe(1);
})->with(RIGHTS_RACE_LEVELS);

/**
 * A committed family: Salma holds it, Karim is its other managing adult, and one child.
 *
 * @return array{salma: User, karim: User, group: FamilyGroup, member: FamilyMember, child: Person}
 */
function rightsRaceFamily(): array
{
    [$salma, $holder] = rightsRacePatient();
    [$karim, $own] = rightsRacePatient();

    return rightsRaceCommitted(function () use ($salma, $holder, $karim, $own): array {
        $group = FamilyGroup::factory()->create(['max_members_snapshot' => 6]);
        FamilyMember::factory()->holder()->create(['family_group_id' => $group->id, 'person_id' => $holder->id]);
        $member = FamilyMember::factory()->adult()->create(['family_group_id' => $group->id, 'person_id' => $own->id]);
        $child = Person::factory()->dependant()->create(['display_name' => 'Tuni']);
        FamilyMember::factory()->dependant()->create(['family_group_id' => $group->id, 'person_id' => $child->id]);
        foreach ([$salma, $karim] as $user) {
            app(SyncPatientSideRoles::class)->handle($user);
        }

        return ['salma' => $salma, 'karim' => $karim, 'group' => $group->refresh(), 'member' => $member, 'child' => $child];
    });
}

/*
 * plan-WP-08, decisions after RW8D1: what ends the right to ask against the step of staff that relies on it. Both take the
 * family group first, so whichever commits first stands and the other sees it.
 */
it('an asker who loses the right against operations closing their request: the first one stands, the other sees it', function (string $how, string $goesFirst, string $isolation): void {
    ['salma' => $salma, 'karim' => $karim, 'group' => $group, 'member' => $member, 'child' => $child] = rightsRaceFamily();
    $ops = rightsRaceStaff(['OPS'], 'Ops One');
    $request = rightsRaceRequest($karim, $child, 'correction', 'in_progress');
    $moves = [
        'the right ends' => fn () => match ($how) {
            'leaves' => app(LeaveFamily::class)->handle($karim, $group->id),
            'is taken out' => app(RemoveFamilyAdult::class)->handle($salma, $group->id, $member->id),
            'child removed' => (function () use ($salma, $group, $child): void {
                auth()->setUser($salma);
                app(RemoveDependant::class)->handle($salma, $group->id, $child->id);
            })(),
        },
        'staff close' => fn () => app(TransitionDataRequest::class)->handle($ops, $request->id, 'done', outcome: 'We corrected it'),
    ];

    $results = rightsRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'staff close' ? 'the right ends' : 'staff close']);

    $told = (int) rightsRaceValue($this->a, "SELECT count(*) FROM notifications WHERE user_id = ? AND template_key = 'accounts.data_request_closed'", [$karim->id]);
    expect($results)->toBe($goesFirst === 'staff close' ? ['ok', 'ok'] : ['ok', 'data_request_closed'])
        ->and(rightsRaceValue($this->a, 'SELECT status FROM data_rights_requests WHERE id = ?', [$request->id]))->toBe($goesFirst === 'staff close' ? 'done' : 'cancelled')
        ->and((int) rightsRaceValue($this->a, "SELECT count(*) FROM audit_logs WHERE subject_id = ? AND action LIKE 'data_request.%'", [$request->id]))->toBe(1)
        ->and($told)->toBe($goesFirst === 'staff close' ? 0 : 1);
})->with(['leaves', 'is taken out', 'child removed'])->with(['the right ends', 'staff close'])->with(RIGHTS_RACE_LEVELS);

it('an adult who leaves against the other manager asking for the same deletion: the new ask is never the dead one', function (string $goesFirst, string $isolation): void {
    ['salma' => $salma, 'karim' => $karim, 'group' => $group, 'child' => $child] = rightsRaceFamily();
    $old = rightsRaceRequest($karim, $child, 'deletion');
    $moves = [
        'leave' => fn () => app(LeaveFamily::class)->handle($karim, $group->id),
        'ask' => fn (): string => app(MakeDataRequest::class)->handle($salma, $child->id, 'deletion')[0]->id,
    ];

    $results = rightsRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'leave' ? 'ask' : 'leave']);

    $open = rightsRaceValue($this->a, "SELECT id FROM data_rights_requests WHERE person_id = ? AND status = 'received'", [$child->id]);
    if ($goesFirst === 'leave') {
        // Salma gets a request in Salma's own name.
        expect($results)->toBe(['ok', $open])->and($open)->not->toBe($old->id);
    } else {
        // Salma was shown Karim's while it lived; it closes with the right it stood on, and Salma is told to ask again.
        $told = (int) rightsRaceValue($this->a, "SELECT count(*) FROM notifications WHERE user_id = ? AND template_key = 'accounts.data_request_unfinished'", [$salma->id]);
        expect($results)->toBe([$old->id, 'ok'])->and($open)->toBeFalse()->and($told)->toBe(1);
    }
    expect(rightsRaceValue($this->a, 'SELECT status FROM data_rights_requests WHERE id = ?', [$old->id]))->toBe('cancelled');
})->with(['leave', 'ask'])->with(RIGHTS_RACE_LEVELS);

/* The second question, under the lock: whoever lost the right while they waited is told nothing is there, not that it is closed. */
it('an adult who leaves against their own cancel or ask: after the leaving there is nothing for them', function (string $what, string $isolation): void {
    ['karim' => $karim, 'group' => $group, 'child' => $child] = rightsRaceFamily();
    $request = rightsRaceRequest($karim, $child, 'deletion');
    $second = match ($what) {
        'cancel' => fn () => app(CancelDataRequest::class)->handle($karim, $request->id),
        'ask' => fn () => app(MakeDataRequest::class)->handle($karim, $child->id, 'correction', 'The name is wrong'),
    };

    $results = rightsRaceInTurn($isolation, fn () => app(LeaveFamily::class)->handle($karim, $group->id), $second);

    expect($results)->toBe(['ok', 'not_found'])
        ->and((int) rightsRaceValue($this->a, 'SELECT count(*) FROM data_rights_requests WHERE person_id = ?', [$child->id]))->toBe(1)
        ->and(rightsRaceValue($this->a, 'SELECT status FROM data_rights_requests WHERE id = ?', [$request->id]))->toBe('cancelled');
})->with(['cancel', 'ask'])->with(RIGHTS_RACE_LEVELS);

it('a medical lead who works on a request while operations take it over: the step finds it is no longer theirs', function (string $isolation): void {
    [$user, $person] = rightsRacePatient();
    $ops = rightsRaceStaff(['OPS'], 'Ops One');
    $lead = rightsRaceStaff(['ML'], 'Lead One');
    $request = rightsRaceRequest($user, $person, 'correction');
    rightsRaceCommitted(fn () => DB::table('data_rights_requests')->where('id', $request->id)->update(['assigned_to' => $lead->id]));

    $results = rightsRaceInTurn($isolation, fn () => app(TransitionDataRequest::class)->assignToMe($ops, $request->id), function () use ($lead, $request): string {
        try {
            app(TransitionDataRequest::class)->handle($lead, $request->id, 'in_progress');
        } catch (AuthorizationException) {
            return 'not_theirs';
        }

        return 'ok';
    });

    expect($results)->toBe(['ok', 'not_theirs'])
        ->and(rightsRaceValue($this->a, 'SELECT status FROM data_rights_requests WHERE id = ?', [$request->id]))->toBe('received');
})->with(RIGHTS_RACE_LEVELS);

/* Why the family groups are locked before the person: a new ask has no row yet that the leaving could wait for. */
it('an ask that goes first against the leaving of the one who asks: the leaving finds it and closes it', function (string $isolation): void {
    ['karim' => $karim, 'group' => $group, 'child' => $child] = rightsRaceFamily();

    $results = rightsRaceInTurn($isolation, function () use ($karim, $child): string {
        app(MakeDataRequest::class)->handle($karim, $child->id, 'correction', 'The name is wrong');

        return 'ok';
    }, fn () => app(LeaveFamily::class)->handle($karim, $group->id));

    expect($results)->toBe(['ok', 'ok'])
        ->and(rightsRaceValue($this->a, 'SELECT string_agg(status, \',\') FROM data_rights_requests WHERE person_id = ?', [$child->id]))->toBe('cancelled');
})->with(RIGHTS_RACE_LEVELS);
