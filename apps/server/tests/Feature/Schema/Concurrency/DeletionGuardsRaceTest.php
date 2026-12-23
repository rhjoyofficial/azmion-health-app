<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Crypto\BlindIndex;
use App\Core\Crypto\InviteCodeMac;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Actions\Caregivers\EndCaregiverLink;
use App\Modules\Accounts\Actions\Family\LeaveFamily;
use App\Modules\Accounts\Actions\Invitations\AcceptInvitation;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountPermissions;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\Families;
use App\Modules\Foundation\Support\SecondStepLock;
use Carbon\CarbonImmutable;
use Database\Seeders\Accounts\ConsentDocumentSeeder;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\RaceTurn;

/*
 * The database guards of a deletion (migration 003090) and the caregiver paths beside them, under two real transactions
 * that COMMIT, at READ COMMITTED and REPEATABLE READ (review RW8F0, findings M3, M4 and M5). The writes of an accept are
 * made here by hand, because these tests are about what the database holds whoever writes. The pattern, the children and the
 * cleanup are those of AccountsRaceTest (copied, not called: a parallel process may not have loaded that file). Helpers
 * carry the prefix dgRace (Pest helpers are global).
 */

const DG_RACE_LEVELS = ['READ COMMITTED', 'REPEATABLE READ'];

function dgRacePdo(string $name): PDO
{
    $default = config('database.default');
    config(["database.connections.{$name}" => config("database.connections.{$default}")]);
    DB::purge($name);
    $pdo = DB::connection($name)->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

/** @param  list<mixed>  $params */
function dgRaceValue(PDO $pdo, string $sql, array $params = []): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
}

/**
 * Runs $make in a committed transaction on connection A, with the factories writing there.
 *
 * @template T
 *
 * @param  Closure(): T  $make
 * @return T
 */
function dgRaceCommitted(Closure $make): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('dg_race_a');
    try {
        return DB::connection('dg_race_a')->transaction($make);
    } finally {
        DB::setDefaultConnection($default);
    }
}

function dgRaceCleanup(PDO $pdo, string $marker): void
{
    $pdo->exec("SET lock_timeout = '0'");
    $pdo->exec('SET session_replication_role = replica');
    $list = $pdo->prepare("SELECT c.relname FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.atttypid = 'uuid'::regtype
        WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition");
    $list->execute();
    foreach ($list->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $pdo->prepare("DELETE FROM \"{$table}\" WHERE id >= ?::uuid")->execute([$marker]);
    }
    $pdo->prepare('DELETE FROM ledger_balances WHERE account_id >= ?::uuid')->execute([$marker]);
    $pdo->prepare('DELETE FROM doctor_specialities WHERE doctor_id >= ?::uuid')->execute([$marker]);
    $pdo->exec('SET session_replication_role = DEFAULT');
}

/**
 * A committed family: a holder (the group's holder row), $adults more adults and $dependants dependants.
 *
 * @return array{group: string, holder: string, holderPerson: string, holderUser: string}
 */
function dgRaceFamily(int $max, int $adults = 0, int $dependants = 0): array
{
    return dgRaceCommitted(function () use ($max, $adults, $dependants): array {
        $group = FamilyGroup::factory()->create(['max_members_snapshot' => $max]);
        $holder = FamilyMember::factory()->holder()->create(['family_group_id' => $group->id]);
        FamilyMember::factory()->count($adults)->adult()->create(['family_group_id' => $group->id]);
        FamilyMember::factory()->count($dependants)->dependant()->create(['family_group_id' => $group->id]);
        $person = Person::query()->findOrFail($holder->person_id);

        return ['group' => $group->id, 'holder' => $holder->id, 'holderPerson' => $person->id, 'holderUser' => (string) $person->user_id];
    });
}

/** @return list<string> committed person ids: logins when $withLogin, dependants (no login) otherwise */
function dgRacePersons(int $count, bool $withLogin): array
{
    return dgRaceCommitted(fn (): array => array_values(array_map(
        fn (Person $person): string => $person->id,
        ($withLogin ? Person::factory() : Person::factory()->dependant())->count($count)->create()->all(),
    )));
}

beforeEach(function (): void {
    $this->marker = (string) Str::uuid7();
    TestClock::install(CarbonImmutable::now('UTC')->addSecond()->startOfSecond()->format('Y-m-d H:i:s'));
    $this->a = dgRacePdo('dg_race_a');
});

afterEach(function (): void {
    dgRaceCleanup($this->a, $this->marker);
});

const DG_RACE_CHILD = 'dg_race_child';

/**
 * @param  list<Closure(): mixed>  $works
 * @return list<string> what each child answered, in the order of $works
 */
function dgRaceParallel(string $isolation, array $works): array
{
    $config = config('database.connections.'.config('database.default'));
    $config['isolation_level'] = strtolower($isolation);
    config(['database.connections.'.DG_RACE_CHILD => $config]);

    $children = [];
    foreach ($works as $work) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = $pair === false ? -1 : pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('dgRaceParallel: no child');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            dgRaceChild($pair[1], $work);
        }
        fclose($pair[1]);
        $children[$pid] = $pair[0];
    }
    $ready = array_map(fn (mixed $socket): string => (string) fread($socket, 5), array_values($children));
    foreach ($children as $socket) {
        fwrite($socket, 'g');
    }
    $results = [];
    foreach ($children as $pid => $socket) {
        $results[] = trim((string) stream_get_contents($socket));
        fclose($socket);
        pcntl_waitpid($pid, $status);
    }

    return $ready === array_fill(0, count($works), 'ready') ? $results : ['error: a child did not get ready', ...$results];
}

/** The child side: never returns. Keeps every inherited PDO alive (closing one would end the parent's session). */
function dgRaceChild(mixed $socket, Closure $work): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $result = 'error: no result';
    try {
        DB::setDefaultConnection(DG_RACE_CHILD);
        DB::connection(DG_RACE_CHILD)->statement("SET lock_timeout = '10s'");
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
            $work();
            $result = 'ok';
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

/** A committed login of the patient side with their own person. @return array{0: User, 1: Person} */
function dgRaceLogin(): array
{
    return dgRaceCommitted(function (): array {
        $phone = '+88017'.random_int(10000000, 99999999);
        $user = User::factory()->create(['phone_enc' => $phone, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $phone)]);

        return [$user, Person::factory()->create(['user_id' => $user->id])];
    });
}

/** A committed pending invitation with a code the test knows ('123456'), to $to. @param array<string, mixed> $change */
function dgRaceInvitation(User $to, array $change): AccountInvitation
{
    return dgRaceCommitted(function () use ($to, $change): AccountInvitation {
        $id = (string) Str::uuid7();

        return AccountInvitation::factory()->create([
            'id' => $id, 'phone_hash' => $to->phone_hash, 'phone_last3' => substr((string) $to->phone_enc, -3), 'invite_code_hash' => InviteCodeMac::of($id, '123456'), ...$change,
        ]);
    });
}

function dgRaceMayEnter(User $by, AccountInvitation $invitation, string $code = '123456'): Closure
{
    return dgRaceMayAct(fn () => app(AcceptInvitation::class)->handle($by, $invitation->id, $code, ['family_membership' => true], ['family_membership' => 1]));
}

/**
 * $work with the permissions to act for a dependant and to invite an adult for everyone: there is no permission catalogue
 * in these races, and what they decide has its own tests (SecurityRoundRolesTest, HandOverInvitationsTest).
 */
function dgRaceMayAct(Closure $work): Closure
{
    return function () use ($work): void {
        app()->instance(PermissionLookup::class, new class implements PermissionLookup
        {
            public function permissionsFor(User $user): array
            {
                return [AccountPermissions::ACTING_FOR, AccountPermissions::FAMILY];
            }
        });
        $work();
    };
}

/**
 * Two works that really overlap, in a fixed order, with no pause to rely on. $first runs in a transaction that stays
 * open and signals (RaceTurn); $second starts at the signal; $first commits only when PostgreSQL itself shows a session
 * waiting for one of its locks. $then, if given, runs in $first's transaction at that moment, just before the commit.
 * A $second that ends without ever waiting has not met $first: $first then answers with an error, so a case can never
 * pass with one side after the other. Every wait ends at a signal or at what PostgreSQL reports; the limits only end a
 * broken run, so they are a minute long, for a machine under full load.
 *
 * @param  Closure(): mixed  $first
 * @param  Closure(): mixed  $second
 * @param  (Closure(): mixed)|null  $then
 * @return list<string> what $first (with $then) and $second answered
 */
function dgRaceOverlap(string $isolation, Closure $first, Closure $second, ?Closure $then = null): array
{
    [$turn, $over] = [RaceTurn::path(), RaceTurn::path()];
    try {
        return dgRaceParallel($isolation, [
            fn () => DB::transaction(function () use ($first, $then, $turn, $over): void {
                $first();
                RaceTurn::signal($turn);
                dgRaceUntilWaitedFor($over);
                if ($then !== null) {
                    $then();
                }
            }),
            function () use ($second, $turn, $over): void {
                try {
                    RaceTurn::await($turn, 60_000);
                    $second();
                } finally {
                    RaceTurn::signal($over);
                }
            },
        ]);
    } finally {
        array_map(RaceTurn::cleanUp(...), [$turn, $over]);
    }
}

/** Returns once another session waits for a lock this session holds (pg_locks is read live, also at REPEATABLE READ). $over signalled before that is an error. */
function dgRaceUntilWaitedFor(string $over, int $timeoutMs = 60_000): void
{
    $deadline = hrtime(true) + $timeoutMs * 1_000_000;
    while (! DB::scalar('SELECT EXISTS (SELECT 1 FROM pg_locks WHERE NOT granted AND pg_backend_pid() = ANY (pg_blocking_pids(pid)))')) {
        clearstatcache(true, $over);
        if (is_file($over)) {
            throw new RuntimeException('dgRaceOverlap: the second side ended without waiting for the first, the two never met');
        }
        if (hrtime(true) > $deadline) {
            throw new RuntimeException("dgRaceOverlap: after {$timeoutMs} ms the second side neither waits for the first nor has ended");
        }
        usleep(10_000);
    }
}

/** $work in one transaction with a single attempt: a deadlock or a serialization failure is an error, not a second try. */
function dgRaceOnce(Closure $work): Closure
{
    return fn () => DB::transaction($work);
}

/** A deletion operations work on, committed. */
function dgRaceAsked(string $person, string $by): string
{
    return dgRaceCommitted(fn (): string => DataRightsRequest::factory()->create(['person_id' => $person, 'requested_by' => $by, 'type' => 'deletion', 'status' => 'in_progress'])->id);
}

function dgRaceStaff(): string
{
    return dgRaceCommitted(fn (): string => User::factory()->kind('staff')->create()->id);
}

/** What an accept writes into the request: switched off for 60 days. */
function dgRaceSwitch(string $request, string $staff): void
{
    DB::update("UPDATE data_rights_requests SET status = 'switched_off', accepted_by = ?, switched_off_at = now(), erase_after = now() + interval '60 days' WHERE id = ?", [$staff, $request]);
}

/** What an accept writes into the login. */
function dgRaceClose(string $user): void
{
    DB::update("UPDATE users SET status = 'closed', closed_at = now() WHERE id = ?", [$user]);
}

/** The rows of an accept under the locks of decision 33, in its order: the families, the person, the login; then the writes. */
function dgRaceAccept(string $group, string $person, string $user, string $request, string $staff): Closure
{
    return function () use ($group, $person, $user, $request, $staff): void {
        app(Families::class)->lock($group);
        DB::update('UPDATE persons SET updated_at = updated_at WHERE id = ?', [$person]);
        app(SecondStepLock::class)->lockUser($user);
        dgRaceSwitch($request, $staff);
        dgRaceClose($user);
    };
}

/** The adults of a family who are in use, and its dependants. @return array{adults: int, dependants: int} */
function dgRaceLeft(PDO $pdo, string $group): array
{
    return [
        'adults' => (int) dgRaceValue($pdo, "SELECT count(*) FROM family_members m JOIN persons p ON p.id = m.person_id JOIN users u ON u.id = p.user_id
            WHERE m.family_group_id = ? AND m.left_at IS NULL AND m.member_role <> 'dependant' AND u.status = 'active'", [$group]),
        'dependants' => (int) dgRaceValue($pdo, "SELECT count(*) FROM family_members WHERE family_group_id = ? AND left_at IS NULL AND member_role = 'dependant'", [$group]),
    ];
}

/** Karim holds the family, Salma is the other adult, one child. @return array{group: string, karim: array{string, string}, salma: array{string, string}} person id and user id of each */
function dgRaceTwoAdults(PDO $pdo): array
{
    $family = dgRaceFamily(6, 1, 1);
    $salma = (string) dgRaceValue($pdo, "SELECT person_id FROM family_members WHERE family_group_id = ? AND member_role = 'adult'", [$family['group']]);

    return [
        'group' => $family['group'],
        'karim' => [$family['holderPerson'], $family['holderUser']],
        'salma' => [$salma, (string) dgRaceValue($pdo, 'SELECT user_id FROM persons WHERE id = ?', [$salma])],
    ];
}

/** Lost to the guard named, or told by PostgreSQL to start again. */
function dgRaceRefused(string $answer, string $guard): bool
{
    return str_contains($answer, $guard) || str_contains($answer, 'could not serialize');
}

describe('a login and its deletion say the same, also under two transactions (review RW8F0, M4)', function (): void {
    it('a login given to a dependant against the accept of their deletion: one of the two', function (string $goesFirst, string $isolation): void {
        [$child] = dgRacePersons(1, false);
        [$asker] = dgRaceLogin();
        $request = dgRaceAsked($child, $asker->id);
        $login = dgRaceCommitted(fn (): string => User::factory()->create()->id);
        $staff = dgRaceStaff();
        $moves = [
            // The check at commit is asked early, so that it stands before the other side starts.
            'accept' => function () use ($request, $staff): void {
                dgRaceSwitch($request, $staff);
                DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
            },
            'login' => fn () => DB::update('UPDATE persons SET user_id = ? WHERE id = ?', [$login, $child]),
        ];

        [$first, $second] = dgRaceOverlap($isolation, $moves[$goesFirst], dgRaceOnce($moves[$goesFirst === 'accept' ? 'login' : 'accept']));

        expect($first)->toBe('ok')
            ->and(dgRaceRefused($second, 'users_closed_with_deletion_guard'))->toBeTrue($second)
            ->and((int) dgRaceValue($this->a, "SELECT count(*) FROM persons p JOIN data_rights_requests r ON r.person_id = p.id WHERE p.id = ? AND p.user_id IS NOT NULL AND r.status = 'switched_off'", [$child]))->toBe(0)
            ->and(dgRaceValue($this->a, 'SELECT status FROM data_rights_requests WHERE id = ?', [$request]))->toBe($goesFirst === 'accept' ? 'switched_off' : 'in_progress');
    })->with(['accept', 'login'])->with(DG_RACE_LEVELS);
});

describe('no child is left without an adult in use (decision 12, review RW8F0, M3)', function (): void {
    beforeEach(function (): void {
        dgRaceCommitted(function (): void {
            (new SettingDefinitionSeeder)->run();
            (new ConsentDocumentSeeder)->run();
            (new NotificationTemplateSeeder)->run();
        });
        $pdo = $this->a;
        $this->beforeApplicationDestroyed(fn () => $pdo->exec('DELETE FROM setting_definitions'));
    });

    it('the write that switches one adult off holds the family by itself: the other one cannot leave beside it', function (string $isolation): void {
        ['group' => $group, 'karim' => [$karim, $karimUser], 'salma' => [, $salmaUser]] = dgRaceTwoAdults($this->a);
        $request = dgRaceAsked($karim, $karimUser);
        $staff = dgRaceStaff();
        $salma = User::on('dg_race_a')->findOrFail($salmaUser);

        $results = dgRaceOverlap($isolation, function () use ($request, $staff, $karimUser): void {
            dgRaceSwitch($request, $staff);
            dgRaceClose($karimUser);
        }, fn () => app(LeaveFamily::class)->handle($salma, $group));

        expect($results)->toBe(['ok', 'last_adult_with_dependants'])->and(dgRaceLeft($this->a, $group))->toBe(['adults' => 1, 'dependants' => 1]);
    })->with(DG_RACE_LEVELS);

    it('an accept in the lock order of decision 33 against the leave of the other adult: one of the two, no deadlock, no second attempt', function (string $goesFirst, string $isolation): void {
        ['group' => $group, 'karim' => [$karim, $karimUser], 'salma' => [, $salmaUser]] = dgRaceTwoAdults($this->a);
        $accept = dgRaceAccept($group, $karim, $karimUser, dgRaceAsked($karim, $karimUser), dgRaceStaff());
        $salma = User::on('dg_race_a')->findOrFail($salmaUser);
        $leave = fn () => app(LeaveFamily::class)->handle($salma, $group);

        [$first, $second] = dgRaceOverlap($isolation, $goesFirst === 'accept' ? $accept : $leave, dgRaceOnce($goesFirst === 'accept' ? $leave : $accept));

        expect($first)->toBe('ok')
            ->and($second === 'last_adult_with_dependants' || dgRaceRefused($second, 'last-adult rule'))->toBeTrue($second)
            ->and($second)->not->toContain('deadlock')
            ->and(dgRaceLeft($this->a, $group))->toBe(['adults' => 1, 'dependants' => 1]);
    })->with(['accept', 'leave'])->with(DG_RACE_LEVELS);

    it('the accepts of both adults at the same moment: one of the two, no deadlock', function (string $isolation): void {
        ['group' => $group, 'karim' => [$karim, $karimUser], 'salma' => [$salma, $salmaUser]] = dgRaceTwoAdults($this->a);
        $staff = dgRaceStaff();

        [$first, $second] = dgRaceOverlap($isolation, dgRaceAccept($group, $karim, $karimUser, dgRaceAsked($karim, $karimUser), $staff),
            dgRaceOnce(dgRaceAccept($group, $salma, $salmaUser, dgRaceAsked($salma, $salmaUser), $staff)));

        expect($first)->toBe('ok')
            ->and(dgRaceRefused($second, 'last-adult rule'))->toBeTrue($second)
            ->and(dgRaceLeft($this->a, $group))->toBe(['adults' => 1, 'dependants' => 1]);
    })->with(DG_RACE_LEVELS);

    it('ends the link of one caregiver while another is let in for the same patient: no deadlock, no second attempt (review RW8F0, M5)', function (string $order): void {
        [$patient, $person] = dgRaceLogin();
        [$one] = dgRaceLogin();
        [$two] = dgRaceLogin();
        $invite = fn (User $to): AccountInvitation => dgRaceInvitation($to, ['kind' => 'caregiver', 'family_group_id' => null, 'person_id' => $person->id, 'scopes' => ['bookings'], 'invited_by' => $patient->id]);
        expect(dgRaceParallel('READ COMMITTED', [dgRaceMayEnter($one, $invite($one))]))->toBe(['ok']);
        $link = (string) dgRaceValue($this->a, 'SELECT id FROM caregiver_links WHERE person_id = ?', [$person->id]);
        $end = dgRaceOnce(fn () => app(EndCaregiverLink::class)->handle($patient, $link));
        $accept = dgRaceOnce(dgRaceMayEnter($two, $invite($two)));

        $results = $order === 'accept first'
            // The accept has the person row; the end waits for it and must hold no login by then, because the accept needs them.
            ? dgRaceOverlap('READ COMMITTED', fn () => Person::query()->whereKey($person->id)->lockForUpdate()->firstOrFail(), $end, $accept)
            : dgRaceOverlap('READ COMMITTED', $end, $accept);

        expect($results)->toBe(['ok', 'ok'])
            ->and(dgRaceValue($this->a, 'SELECT status FROM caregiver_links WHERE id = ?', [$link]))->toBe('revoked')
            ->and((int) dgRaceValue($this->a, "SELECT count(*) FROM caregiver_links WHERE person_id = ? AND status = 'active'", [$person->id]))->toBe(1);
    })->with(['accept first', 'end first']);
});
