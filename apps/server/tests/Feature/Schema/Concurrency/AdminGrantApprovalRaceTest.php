<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Http\StaleWrite;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Foundation\Actions\DecideStaffApproval;
use App\Modules\Foundation\Actions\SetStaffRoles;
use App\Modules\Foundation\Models\StaffApproval;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\RaceTurn;

/*
 * The races of the owner's decision B (21 Dec 2026: an ADM grant waits for a second admin whenever another usable admin
 * exists), at READ COMMITTED and REPEATABLE READ, with real commits: the real Actions in forked children, each on its own
 * connection. The order is set by RaceTurn (tests/Support/RaceTurn.php, the lesson of step 7): the child that goes first
 * signals once its write is done inside its still-open transaction and holds its locks a while; the other starts only
 * after that signal, never after a fixed head start. Who may act is not under test (every key and a fresh step-up are
 * faked in each child); the database, the request row and the roles version decide. The harness is the one of
 * StaffApprovalRaceTest, copied with its own prefix (Pest helpers are global functions). Every row made is removed at
 * the end by its UUIDv7 key.
 */

const ADMIN_GRANT_RACE_CHILD = 'admin_grant_race_child';

function adminGrantRacePdo(): PDO
{
    $default = config('database.default');
    config(['database.connections.admin_grant_race_a' => config("database.connections.{$default}")]);
    DB::purge('admin_grant_race_a');
    $pdo = DB::connection('admin_grant_race_a')->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

/**
 * Runs $work in $count forked children at once, each on its own connection at $isolation: 'ok', the refusal code
 * (any exception with a `problem` code, or stale_write), or 'error: ...' per child, sorted.
 *
 * @param  Closure(int): mixed  $work
 * @return list<string>
 */
function adminGrantRaceParallel(int $count, string $isolation, Closure $work): array
{
    $config = config('database.connections.'.config('database.default'));
    $config['isolation_level'] = strtolower($isolation);
    config(['database.connections.'.ADMIN_GRANT_RACE_CHILD => $config]);

    $children = [];
    for ($i = 0; $i < $count; $i++) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('adminGrantRaceParallel: no socket pair');
        }
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('adminGrantRaceParallel: fork failed');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            adminGrantRaceChild($pair[1], $i, $work);
        }
        fclose($pair[1]);
        $children[$pid] = $pair[0];
    }
    foreach ($children as $socket) {
        if (fread($socket, 5) !== 'ready') {
            throw new RuntimeException('adminGrantRaceParallel: a child did not get ready');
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
    sort($results);

    return $results;
}

/** The child side: never returns. Keeps every inherited PDO alive (closing one would end the parent's session). */
function adminGrantRaceChild(mixed $socket, int $number, Closure $work): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $result = 'error: no result';
    try {
        DB::setDefaultConnection(ADMIN_GRANT_RACE_CHILD);
        DB::connection(ADMIN_GRANT_RACE_CHILD)->statement("SET lock_timeout = '10s'");
        fwrite($socket, 'ready');
        fread($socket, 1);
        try {
            $work($number);
            $result = 'ok';
        } catch (Throwable $e) {
            $result = match (true) {
                property_exists($e, 'problem') && is_string($e->problem) => $e->problem,
                $e instanceof StaleWrite => 'stale_write',
                default => 'error: '.$e::class.': '.str_replace("\n", ' ', $e->getMessage()),
            };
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
function adminGrantRaceCommitted(Closure $make): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('admin_grant_race_a');
    try {
        return DB::connection('admin_grant_race_a')->transaction($make);
    } finally {
        DB::setDefaultConnection($default);
    }
}

function adminGrantRaceCleanupSince(PDO $pdo, string $marker): void
{
    $pdo->exec("SET lock_timeout = '0'");
    $pdo->exec('SET session_replication_role = replica');
    $pdo->prepare('DELETE FROM role_permissions WHERE role_id >= ?::uuid OR permission_id >= ?::uuid')->execute([$marker, $marker]);
    $query = $pdo->query("SELECT c.relname FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.atttypid = 'uuid'::regtype
        WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition");
    if ($query === false) {
        throw new RuntimeException('adminGrantRaceCleanupSince: the table list did not come back');
    }
    $tables = $query->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        $pdo->prepare("DELETE FROM \"{$table}\" WHERE id >= ?::uuid")->execute([$marker]);
    }
    $pdo->prepare('DELETE FROM staff_profiles WHERE user_id >= ?::uuid')->execute([$marker]);
    $pdo->exec('DELETE FROM personal_access_tokens p WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.id = p.tokenable_id)');
    $pdo->exec('SET session_replication_role = DEFAULT');
}

/** @param  list<mixed>  $params */
function adminGrantRaceValue(PDO $pdo, string $sql, array $params = []): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
}

/** @param  list<string>  $roles */
function adminGrantRaceStaff(array $roles, string $name): User
{
    return adminGrantRaceCommitted(fn (): User => AccessFixtures::staff($roles, $name));
}

/** The id of the pending request the set-up opened (SetStaffRoles answers it when the save waits). */
function adminGrantRaceApprovalId(mixed $approval): string
{
    if (! $approval instanceof StaffApproval) {
        throw new RuntimeException('adminGrantRaceApprovalId: the roles save did not open a request');
    }

    return $approval->id;
}

function adminGrantRaceUser(string $id): User
{
    return User::query()->findOrFail($id);
}

/** The active role codes of $userId, sorted, read on the parent's own connection. */
function adminGrantRaceCodes(PDO $pdo, string $userId): string
{
    return (string) adminGrantRaceValue($pdo, "SELECT coalesce(string_agg(r.code, ',' ORDER BY r.code), '') FROM user_roles ur
        JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ?::uuid AND ur.revoked_at IS NULL", [$userId]);
}

beforeEach(function (): void {
    // The marker first, from the real clock, then the clock frozen at the next whole second: every id the frozen clock
    // makes (the audit rows) then sorts after the marker and the cleanup removes it. Frozen at the start of the current
    // second, with the marker taken after it, those ids sorted before the marker and stayed behind.
    $this->marker = (string) Str::uuid7();
    TestClock::install(CarbonImmutable::now('UTC')->addSecond()->startOfSecond()->format('Y-m-d H:i:s'));
    $this->pdo = adminGrantRacePdo();
    $this->turn = RaceTurn::path();
    // The Actions read settings and the catalogue on their own connections: commit both for the test, delete them after
    // the test transaction has rolled back.
    if ((int) adminGrantRaceValue($this->pdo, 'SELECT count(*) FROM setting_definitions') === 0) {
        adminGrantRaceCommitted(fn () => (new SettingDefinitionSeeder)->run());
        $pdo = $this->pdo;
        $this->beforeApplicationDestroyed(fn () => $pdo->exec('DELETE FROM setting_definitions'));
    }
    if ((int) adminGrantRaceValue($this->pdo, 'SELECT count(*) FROM permissions') === 0) {
        adminGrantRaceCommitted(fn () => (new PermissionCatalogueSeeder)->run());
    }
    // Who may act is not under test: every catalogue key and a fresh step-up, in every child.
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

    // A asks ADM for P while B and C are usable admins: a committed pending request.
    $this->requester = adminGrantRaceStaff(['ADM'], 'First Admin');
    $this->b = adminGrantRaceStaff(['ADM'], 'Second Admin');
    $this->c = adminGrantRaceStaff(['ADM'], 'Third Admin');
    $this->target = adminGrantRaceStaff(['OPS'], 'Target Staff');
    $requester = $this->requester;
    $target = $this->target;
    $this->approval = adminGrantRaceCommitted(fn (): mixed => app(SetStaffRoles::class)->handle(adminGrantRaceUser($requester->id),
        adminGrantRaceUser($target->id), ['OPS', 'ADM'], AccessFixtures::rolesVersion($target), 'Race grant'));
});

afterEach(function (): void {
    RaceTurn::cleanUp($this->turn);
    if ($this->pdo->inTransaction()) {
        $this->pdo->rollBack();
    }
    adminGrantRaceCleanupSince($this->pdo, $this->marker);
});

it('Grant: two admins approve the same request at once: exactly one runs, ADM is granted once', function (string $isolation): void {
    $approvalId = adminGrantRaceApprovalId($this->approval);
    $turn = $this->turn;
    $b = $this->b;
    $c = $this->c;

    $results = adminGrantRaceParallel(2, $isolation, function (int $child) use ($approvalId, $turn, $b, $c): void {
        if ($child === 0) {
            // B goes first and holds its locks (the request row, the admins, the target) after its write.
            DB::transaction(function () use ($approvalId, $turn, $b): void {
                app(DecideStaffApproval::class)->approve(adminGrantRaceUser($b->id), StaffApproval::query()->findOrFail($approvalId));
                RaceTurn::signal($turn);
                usleep(400_000);
            });

            return;
        }
        RaceTurn::await($turn);
        app(DecideStaffApproval::class)->approve(adminGrantRaceUser($c->id), StaffApproval::query()->findOrFail($approvalId));
    });

    $state = [
        adminGrantRaceValue($this->pdo, 'SELECT status FROM staff_approvals WHERE id = ?', [$approvalId]),
        adminGrantRaceValue($this->pdo, 'SELECT decided_by::text FROM staff_approvals WHERE id = ?', [$approvalId]),
        adminGrantRaceCodes($this->pdo, $this->target->id),
        (int) adminGrantRaceValue($this->pdo, "SELECT count(*) FROM user_roles ur JOIN roles r ON r.id = ur.role_id
            WHERE ur.user_id = ?::uuid AND r.code = 'ADM'", [$this->target->id]),
        (int) adminGrantRaceValue($this->pdo, "SELECT count(*) FROM audit_logs WHERE action = 'staff.roles_changed' AND subject_id = ?", [$this->target->id]),
        (int) adminGrantRaceValue($this->pdo, "SELECT count(*) FROM audit_logs WHERE action = 'staff_approval.approved' AND subject_id = ?", [$approvalId]),
    ];
    expect($results)->toBe(['approval_not_open', 'ok'], (string) json_encode($results))
        ->and($state)->toBe(['approved', $this->b->id, 'ADM,OPS', 1, 1, 1]);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('Grant: a roles save that changes the set first, then the approval: approval_stale, nothing granted, the request stays pending', function (string $isolation): void {
    $approvalId = adminGrantRaceApprovalId($this->approval);
    $turn = $this->turn;
    $requester = $this->requester;
    $target = $this->target;
    $b = $this->b;
    $version = AccessFixtures::rolesVersion($target);

    $results = adminGrantRaceParallel(2, $isolation, function (int $child) use ($approvalId, $turn, $requester, $target, $b, $version): void {
        if ($child === 0) {
            // A's save adds FIN (no admin power: it runs at once) and holds the target's lock after its write.
            DB::transaction(function () use ($turn, $requester, $target, $version): void {
                app(SetStaffRoles::class)->handle(adminGrantRaceUser($requester->id), adminGrantRaceUser($target->id), ['OPS', 'FIN'], $version, 'Race save');
                RaceTurn::signal($turn);
                usleep(400_000);
            });

            return;
        }
        RaceTurn::await($turn);
        app(DecideStaffApproval::class)->approve(adminGrantRaceUser($b->id), StaffApproval::query()->findOrFail($approvalId));
    });

    $state = [
        adminGrantRaceValue($this->pdo, 'SELECT status FROM staff_approvals WHERE id = ?', [$approvalId]),
        adminGrantRaceCodes($this->pdo, $this->target->id),
        (int) adminGrantRaceValue($this->pdo, "SELECT count(*) FROM audit_logs WHERE action = 'staff.roles_changed' AND subject_id = ?", [$this->target->id]),
    ];
    expect($results)->toBe(['approval_stale', 'ok'], (string) json_encode($results))
        ->and($state)->toBe(['pending', 'FIN,OPS', 1]);
})->with(['READ COMMITTED', 'REPEATABLE READ']);
