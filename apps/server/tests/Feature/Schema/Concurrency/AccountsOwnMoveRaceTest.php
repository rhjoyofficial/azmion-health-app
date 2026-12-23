<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Crypto\BlindIndex;
use App\Core\Crypto\InviteCodeMac;
use App\Core\Notify\Sms\SmsBinding;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Actions\DataRights\MakeDataRequest;
use App\Modules\Accounts\Actions\DataRights\PlaceLegalHold;
use App\Modules\Accounts\Actions\Family\RemoveDependant;
use App\Modules\Accounts\Actions\Family\RemoveFamilyAdult;
use App\Modules\Accounts\Actions\Invitations\AcceptInvitation;
use App\Modules\Accounts\Actions\Moves\AcceptOwnAccountMove;
use App\Modules\Accounts\Actions\Moves\CancelOwnAccountMove;
use App\Modules\Accounts\Actions\Moves\StartOwnAccountMove;
use App\Modules\Accounts\Actions\Moves\StayInFamily;
use App\Modules\Accounts\Actions\Profile\AddAllergy;
use App\Modules\Accounts\Actions\Support\SyncPatientSideRoles;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\DeletionRefused;
use App\Modules\Accounts\Support\Moves\OwnAccountWait;
use App\Modules\Foundation\Actions\GrantRole;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\CodeProblem;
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
use Tests\Support\FlowsFixtures;
use Tests\Support\RaceTurn;

/*
 * The races of WP-08 part F3 (plan-WP-08 decision 38, "Proof"): the own-account move against whatever else happens to the
 * child, to the login that answers or to the family at that moment. The real Actions in forked children, each on its own
 * connection, the second started once the first has written and still holds its transaction open (RaceTurn), at both isolation
 * levels, with real commits. The pattern and the cleanup are the ones of AccountsDeletionRaceTest (copied, not called).
 * Helpers carry the prefix moveRace.
 */

const MOVE_RACE_LEVELS = ['READ COMMITTED', 'REPEATABLE READ'];
const MOVE_RACE_CHILD = 'move_race_child';
const MOVE_RACE_BIRTH = '2008-05-01';

function moveRacePdo(string $name): PDO
{
    config(["database.connections.{$name}" => config('database.connections.'.config('database.default'))]);
    DB::purge($name);
    $pdo = DB::connection($name)->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

/** @param  list<mixed>  $params */
function moveRaceValue(PDO $pdo, string $sql, array $params = []): mixed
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
function moveRaceCommitted(Closure $make): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('move_race');
    try {
        return DB::connection('move_race')->transaction($make);
    } finally {
        DB::setDefaultConnection($default);
    }
}

function moveRaceCleanup(PDO $pdo, string $marker, bool $definitions): void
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
function moveRaceChild(mixed $socket, Closure $work): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $result = 'error: no result';
    try {
        DB::setDefaultConnection(MOVE_RACE_CHILD);
        DB::connection(MOVE_RACE_CHILD)->statement("SET lock_timeout = '10s'");
        // Loading the classes takes longer than the first child waits: before the turn, not inside it.
        array_map(app(...), [AcceptOwnAccountMove::class, StartOwnAccountMove::class, CancelOwnAccountMove::class, StayInFamily::class, MakeDataRequest::class,
            PlaceLegalHold::class, RemoveDependant::class, RemoveFamilyAdult::class, AcceptInvitation::class, AddAllergy::class]);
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
function moveRaceInTurn(string $isolation, Closure $first, Closure $second): array
{
    $config = config('database.connections.'.config('database.default'));
    $config['isolation_level'] = strtolower($isolation);
    config(['database.connections.'.MOVE_RACE_CHILD => $config]);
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
            throw new RuntimeException('moveRaceInTurn: no child');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            moveRaceChild($pair[1], $work);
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
function moveRacePatient(string $birth = '1990-04-12'): array
{
    return moveRaceCommitted(function () use ($birth): array {
        $phone = '+88017'.random_int(10000000, 99999999);
        $user = User::factory()->create(['phone_enc' => $phone, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $phone)]);
        $person = Person::factory()->create(['user_id' => $user->id, 'birth_date' => $birth]);
        FlowsFixtures::consent($user, $person->id);
        // Every patient keeps it, also a holder whose last dependant has moved out: it carries the right to invite an adult.
        app(GrantRole::class)->handle($user, 'PAT');

        return [$user->refresh(), $person];
    });
}

function moveRaceCount(PDO $pdo, string $table, string $where, array $params): int
{
    return (int) moveRaceValue($pdo, "SELECT count(*) FROM {$table} WHERE {$where}", $params);
}

/**
 * A committed family: Salma holds it, Karim is its other managing adult, and one child.
 *
 * @return array{salma: User, holder: Person, karim: User, own: Person, group: FamilyGroup, child: Person}
 */
function moveRaceFamily(string $name = 'Farid', bool $second = true): array
{
    [$salma, $holder] = moveRacePatient();
    [$karim, $own] = moveRacePatient();

    return moveRaceCommitted(function () use ($salma, $holder, $karim, $own, $name, $second): array {
        $group = FamilyGroup::factory()->create(['max_members_snapshot' => 6]);
        FamilyMember::factory()->holder()->create(['family_group_id' => $group->id, 'person_id' => $holder->id]);
        if ($second) {
            FamilyMember::factory()->adult()->create(['family_group_id' => $group->id, 'person_id' => $own->id]);
        }
        $child = Person::factory()->dependant()->create(['display_name' => $name, 'birth_date' => MOVE_RACE_BIRTH]);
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
    $this->a = moveRacePdo('move_race');
    $pdo = $this->a;
    $marker = $this->marker;
    $definitions = (int) moveRaceValue($pdo, 'SELECT count(*) FROM setting_definitions') === 0;
    // After the test's own transaction has rolled back, so nothing it holds is in the way.
    $this->beforeApplicationDestroyed(fn () => moveRaceCleanup($pdo, $marker, $definitions));
    moveRaceCommitted(function () use ($definitions): void {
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

/** A committed move that waits, open for the young person now: its wait is over. */
function moveRaceMove(User $by, FamilyGroup $group, Person $child, User $young): AccountInvitation
{
    return moveRaceCommitted(fn (): AccountInvitation => AccountInvitation::factory()->create([
        'kind' => 'own_account', 'family_group_id' => $group->id, 'person_id' => $child->id, 'invite_code_hash' => null, 'invited_by' => $by->id,
        'phone_hash' => $young->phone_hash, 'phone_last3' => substr((string) $young->phone_enc, -3), 'expires_at' => CarbonImmutable::now()->addDays(7),
    ]));
}

/** The accept as the page of the young person sends it. */
function moveRaceAccept(User $young, AccountInvitation $move): Closure
{
    return function () use ($young, $move): void {
        auth()->setUser($young);
        app(AcceptOwnAccountMove::class)->handle($young, $move->id, ['signup_required' => true, 'signup_optional' => false], ['signup_required' => 1, 'signup_optional' => 1], 'bn');
    };
}

/** Whose login the child has, how many live rows as a dependant, and how many tombstones of merged profiles. @return array{0: string|null, 1: int, 2: int} */
function moveRaceState(PDO $pdo, Person $child, Person $signUp): array
{
    return [
        moveRaceValue($pdo, 'SELECT user_id FROM persons WHERE id = ?', [$child->id]) ?: null,
        moveRaceCount($pdo, 'family_members', "person_id = ? AND member_role = 'dependant' AND left_at IS NULL", [$child->id]),
        moveRaceCount($pdo, 'persons', 'id = ? AND user_id IS NULL AND erased_at IS NOT NULL', [$signUp->id]),
    ];
}

it('two moves for one login: the first child gets it, the second is refused and stays with the family', function (string $isolation): void {
    ['salma' => $salma, 'group' => $group, 'child' => $child] = moveRaceFamily(second: false);
    ['salma' => $other, 'group' => $group2, 'child' => $child2] = moveRaceFamily('Rafi', second: false);
    [$young, $signUp] = moveRacePatient(MOVE_RACE_BIRTH);
    [$one, $two] = [moveRaceMove($salma, $group, $child, $young), moveRaceMove($other, $group2, $child2, $young)];

    $results = moveRaceInTurn($isolation, moveRaceAccept($young, $one), moveRaceAccept($young, $two));

    expect($results)->toBe(['ok', 'own_account_move_refused'])
        ->and(moveRaceState($this->a, $child, $signUp))->toBe([$young->id, 0, 1])
        ->and(moveRaceState($this->a, $child2, $signUp))->toBe([null, 1, 1])
        ->and(moveRaceCount($this->a, 'deletion_logs', 'record_id = ?', [$signUp->id]))->toBe(1);
})->with(MOVE_RACE_LEVELS);

it('one accept sent twice: one move', function (string $isolation): void {
    ['salma' => $salma, 'group' => $group, 'child' => $child] = moveRaceFamily(second: false);
    [$young, $signUp] = moveRacePatient(MOVE_RACE_BIRTH);
    $move = moveRaceMove($salma, $group, $child, $young);

    $results = moveRaceInTurn($isolation, moveRaceAccept($young, $move), moveRaceAccept($young, $move));

    expect($results)->toBe(['ok', 'invitation_ended'])
        ->and(moveRaceState($this->a, $child, $signUp))->toBe([$young->id, 0, 1])
        ->and(moveRaceCount($this->a, 'audit_logs', "action = 'own_account_move.done' AND subject_id = ?", [$move->id]))->toBe(1);
})->with(MOVE_RACE_LEVELS);

it('the accept against a deletion asked for the child: never a login on a record that is asked to be deleted', function (string $goesFirst, string $isolation): void {
    ['salma' => $salma, 'group' => $group, 'child' => $child] = moveRaceFamily(second: false);
    [$young, $signUp] = moveRacePatient(MOVE_RACE_BIRTH);
    $move = moveRaceMove($salma, $group, $child, $young);
    $moves = ['accept' => moveRaceAccept($young, $move), 'ask' => function () use ($salma, $child): void {
        auth()->setUser($salma);
        app(MakeDataRequest::class)->handle($salma, $child->id, 'deletion');
    }];

    $results = moveRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'accept' ? 'ask' : 'accept']);

    $asked = moveRaceCount($this->a, 'data_rights_requests', "person_id = ? AND type = 'deletion'", [$child->id]);
    expect($results)->toBe($goesFirst === 'accept' ? ['ok', 'not_found'] : ['ok', 'own_account_move_refused'])
        ->and(moveRaceState($this->a, $child, $signUp)[0])->toBe($goesFirst === 'accept' ? $young->id : null)
        ->and($asked)->toBe($goesFirst === 'accept' ? 0 : 1);
})->with(['accept', 'ask'])->with(MOVE_RACE_LEVELS);

it('the accept against a legal hold on either person: nothing is merged under a hold', function (string $whom, string $goesFirst, string $isolation): void {
    ['salma' => $salma, 'group' => $group, 'child' => $child] = moveRaceFamily(second: false);
    [$young, $signUp] = moveRacePatient(MOVE_RACE_BIRTH);
    $move = moveRaceMove($salma, $group, $child, $young);
    $admin = moveRaceCommitted(fn (): User => AccessFixtures::staff(['ADM'], 'Admin One'));
    $held = $whom === 'child' ? $child : $signUp;
    $moves = ['accept' => moveRaceAccept($young, $move), 'hold' => fn () => app(PlaceLegalHold::class)->handle($admin, 'person', $held->id, 'Court order 12 of 2027, Barguna')];

    $results = moveRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'accept' ? 'hold' : 'accept']);

    $merged = moveRaceState($this->a, $child, $signUp)[0] !== null;
    expect($merged)->toBe($goesFirst === 'accept')
        // A tombstone cannot be held any more; the child, who has a login now, can.
        ->and($results)->toBe(match (true) {
            $goesFirst === 'hold' => ['ok', 'own_account_move_refused'],
            $whom === 'child' => ['ok', 'ok'],
            default => ['ok', 'hold_subject_erased'],
        });
})->with(['child', 'login'])->with(['accept', 'hold'])->with(MOVE_RACE_LEVELS);

it('the accept against an allergy written on the sign-up profile: it is never lost in a tombstone', function (string $goesFirst, string $isolation): void {
    ['salma' => $salma, 'group' => $group, 'child' => $child] = moveRaceFamily(second: false);
    [$young, $signUp] = moveRacePatient(MOVE_RACE_BIRTH);
    $move = moveRaceMove($salma, $group, $child, $young);
    $moves = ['accept' => moveRaceAccept($young, $move), 'write' => function () use ($young, $signUp): void {
        auth()->setUser($young);
        app(AddAllergy::class)->handle($young, $signUp->id, ['substance' => 'Penicillin', 'substance_generic' => null, 'reaction_enc' => null, 'severity' => 'severe']);
    }];

    $results = moveRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'accept' ? 'write' : 'accept']);

    expect($results)->toBe($goesFirst === 'accept' ? ['ok', 'not_found'] : ['ok', 'own_account_move_refused'])
        ->and(moveRaceCount($this->a, 'person_allergies', 'person_id = ?', [$signUp->id]))->toBe($goesFirst === 'accept' ? 0 : 1);
})->with(['accept', 'write'])->with(MOVE_RACE_LEVELS);

it('the accept against a cancel of another manager, and against the removal of the child: one of the two', function (string $what, string $goesFirst, string $isolation): void {
    ['salma' => $salma, 'group' => $group, 'child' => $child] = moveRaceFamily(second: false);
    [$young, $signUp] = moveRacePatient(MOVE_RACE_BIRTH);
    $move = moveRaceMove($salma, $group, $child, $young);
    $moves = ['accept' => moveRaceAccept($young, $move), 'other' => function () use ($what, $salma, $group, $child, $move): void {
        auth()->setUser($salma);
        $what === 'cancel' ? app(CancelOwnAccountMove::class)->handle($salma, $child->id, $move->id) : app(RemoveDependant::class)->handle($salma, $group->id, $child->id);
    }];

    $results = moveRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'accept' ? 'other' : 'accept']);

    // The cancel that waited was let in while the child was still theirs; it finds the invitation taken.
    expect($results)->toBe($goesFirst === 'accept' && $what === 'remove' ? ['ok', 'not_found'] : ['ok', 'invitation_ended'])
        ->and(moveRaceState($this->a, $child, $signUp)[0])->toBe($goesFirst === 'accept' ? $young->id : null)
        ->and(moveRaceCount($this->a, 'persons', 'id = ? AND deleted_at IS NOT NULL', [$child->id]))->toBe($what === 'remove' && $goesFirst === 'other' ? 1 : 0);
})->with(['cancel', 'remove'])->with(['accept', 'other'])->with(MOVE_RACE_LEVELS);

it('the accept against a new adult who joins: whoever is in first is asked, and hears of the move', function (string $goesFirst, string $isolation): void {
    ['salma' => $salma, 'karim' => $karim, 'group' => $group, 'child' => $child] = moveRaceFamily(second: false);
    [$young, $signUp] = moveRacePatient(MOVE_RACE_BIRTH);
    $move = moveRaceMove($salma, $group, $child, $young);
    $join = moveRaceCommitted(function () use ($salma, $karim, $group): AccountInvitation {
        $row = AccountInvitation::factory()->create(['family_group_id' => $group->id, 'invited_by' => $salma->id, 'phone_hash' => $karim->phone_hash, 'relationship' => 'spouse']);
        $row->forceFill(['invite_code_hash' => InviteCodeMac::of($row->id, '123456')])->save();

        return $row;
    });
    $moves = ['accept' => moveRaceAccept($young, $move), 'join' => function () use ($karim, $join): void {
        auth()->setUser($karim);
        app(AcceptInvitation::class)->handle($karim, $join->id, '123456', ['family_membership' => true], ['family_membership' => 1]);
    }];

    $results = moveRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'accept' ? 'join' : 'accept']);

    expect($results)->toBe($goesFirst === 'accept' ? ['ok', 'ok'] : ['ok', 'own_account_wait'])
        ->and(moveRaceState($this->a, $child, $signUp)[0])->toBe($goesFirst === 'accept' ? $young->id : null)
        ->and(moveRaceCount($this->a, 'notifications', "user_id = ? AND template_key = 'accounts.own_account_move_started'", [$karim->id]))->toBe($goesFirst === 'accept' ? 0 : 1);
})->with(['accept', 'join'])->with(MOVE_RACE_LEVELS);

it('two managers start a move for one child: one waits, the other reads it', function (string $isolation): void {
    ['salma' => $salma, 'karim' => $karim, 'child' => $child] = moveRaceFamily();
    $start = fn (User $by, string $phone): Closure => function () use ($by, $child, $phone): void {
        auth()->setUser($by);
        app(StartOwnAccountMove::class)->handle($by, $child->id, $phone);
    };

    $results = moveRaceInTurn($isolation, $start($salma, '+8801812345671'), $start($karim, '+8801812345672'));

    expect($results)->toBe(['ok', 'already_invited'])
        ->and(moveRaceCount($this->a, 'account_invitations', "person_id = ? AND kind = 'own_account' AND status = 'pending'", [$child->id]))->toBe(1);
})->with(MOVE_RACE_LEVELS);

it('a start against a deletion asked for the child: never both open', function (string $goesFirst, string $isolation): void {
    ['salma' => $salma, 'karim' => $karim, 'child' => $child] = moveRaceFamily();
    $moves = [
        'start' => function () use ($salma, $child): void {
            auth()->setUser($salma);
            app(StartOwnAccountMove::class)->handle($salma, $child->id, '+8801812345671');
        },
        'ask' => function () use ($karim, $child): void {
            auth()->setUser($karim);
            app(MakeDataRequest::class)->handle($karim, $child->id, 'deletion');
        },
    ];

    $results = moveRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'start' ? 'ask' : 'start']);

    // A request that comes after the start is refused at the accept (condition (g)); before it, there is no start.
    expect($results)->toBe($goesFirst === 'start' ? ['ok', 'ok'] : ['ok', 'own_account_move_refused']);
})->with(['start', 'ask'])->with(MOVE_RACE_LEVELS);

it('two presses on "stay": one place in the family', function (string $isolation): void {
    ['salma' => $salma, 'group' => $group, 'child' => $child] = moveRaceFamily(second: false);
    [$young] = moveRacePatient(MOVE_RACE_BIRTH);
    $move = moveRaceMove($salma, $group, $child, $young);
    moveRaceCommitted(fn () => moveRaceAccept($young, $move)());
    $stay = function () use ($young): void {
        auth()->setUser($young);
        app(StayInFamily::class)->handle($young, ['family_membership' => true], ['family_membership' => 1], 'bn');
    };

    $results = moveRaceInTurn($isolation, $stay, $stay);

    expect($results)->toBe(['ok', 'not_found'])
        ->and(moveRaceCount($this->a, 'family_members', "person_id = ? AND member_role = 'adult' AND left_at IS NULL", [$child->id]))->toBe(1);
})->with(MOVE_RACE_LEVELS);

/** The holder takes the other manager out. */
function moveRaceRemove(User $holder, FamilyGroup $group, Person $adult): Closure
{
    return function () use ($holder, $group, $adult): string {
        auth()->setUser($holder);
        try {
            app(RemoveFamilyAdult::class)->handle($holder, $group->id, (string) FamilyMember::query()->where('family_group_id', $group->id)->where('person_id', $adult->id)->value('id'));
        } catch (AccountsProblem $problem) {
            return $problem->problem;
        }

        return 'ok';
    };
}

it('a start against the removal of the other manager: they are told and stay, or are gone before it', function (string $goesFirst, string $isolation): void {
    ['salma' => $salma, 'karim' => $karim, 'own' => $own, 'group' => $group, 'child' => $child] = moveRaceFamily();
    $moves = ['remove' => moveRaceRemove($salma, $group, $own), 'start' => function () use ($salma, $child): void {
        auth()->setUser($salma);
        app(StartOwnAccountMove::class)->handle($salma, $child->id, '+8801812345671');
    }];

    $results = moveRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'start' ? 'remove' : 'start']);

    expect($results)->toBe($goesFirst === 'start' ? ['ok', 'own_account_move_waiting'] : ['ok', 'ok'])
        ->and(moveRaceCount($this->a, 'family_members', 'person_id = ? AND left_at IS NULL', [$own->id]))->toBe($goesFirst === 'start' ? 1 : 0)
        ->and(moveRaceCount($this->a, 'notifications', "user_id = ? AND template_key = 'accounts.own_account_move_started'", [$karim->id]))->toBe($goesFirst === 'start' ? 1 : 0);
})->with(['start', 'remove'])->with(MOVE_RACE_LEVELS);

it('the accept against the removal of the other manager: neither goes before their days are over, then both do', function (bool $over, string $goesFirst, string $isolation): void {
    ['salma' => $salma, 'own' => $own, 'group' => $group, 'child' => $child] = moveRaceFamily();
    [$young, $signUp] = moveRacePatient(MOVE_RACE_BIRTH);
    $move = moveRaceMove($salma, $group, $child, $young);
    if ($over) {
        moveRaceCommitted(fn () => app(OwnAccountWait::class)->settle($move));
        $this->clock->advance('3 days');
    }
    $accept = moveRaceAccept($young, $move);
    // A refusal is an answer here, not an end of the transaction: what it told the other manager is kept, as in real life.
    $moves = ['remove' => moveRaceRemove($salma, $group, $own), 'accept' => function () use ($accept): string {
        try {
            $accept();
        } catch (AccountsProblem $problem) {
            return $problem->problem;
        }

        return 'ok';
    }];

    $results = moveRaceInTurn($isolation, $moves[$goesFirst], $moves[$goesFirst === 'accept' ? 'remove' : 'accept']);

    $refused = ['accept' => 'own_account_wait', 'remove' => 'own_account_move_waiting'];
    expect($results)->toBe($over ? ['ok', 'ok'] : [$refused[$goesFirst], $refused[$goesFirst === 'accept' ? 'remove' : 'accept']])
        ->and(moveRaceState($this->a, $child, $signUp)[0])->toBe($over ? $young->id : null)
        ->and(moveRaceCount($this->a, 'family_members', 'person_id = ? AND left_at IS NULL', [$own->id]))->toBe($over ? 0 : 1);
})->with(['the days run' => false, 'the days are over' => true])->with(['accept', 'remove'])->with(MOVE_RACE_LEVELS);
