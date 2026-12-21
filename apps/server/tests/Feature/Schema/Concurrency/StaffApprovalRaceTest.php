<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Crypto\BlindIndex;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Foundation\Actions\ChangeStaffPhone;
use App\Modules\Foundation\Actions\DecideStaffApproval;
use App\Modules\Foundation\Actions\RequestStaffApproval;
use App\Modules\Foundation\Models\StaffApproval;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;

/*
 * The races of the real second admin approval (WP-09 security review 19 Dec, departure FIX-1), at READ COMMITTED and
 * REPEATABLE READ, with real commits: the real Actions in forked children, each on its own connection, released together
 * at a barrier (the harness of Wp09RaceTest (Access), copied with its own prefix because Pest helpers are global
 * functions). Who may act is not under test here (every key and a fresh step-up are faked in each child); the database
 * and the request row decide. Every row made is removed at the end by its UUIDv7 key.
 */

const STAFF_APPROVAL_RACE_CHILD = 'staff_approval_race_child';

function staffApprovalRacePdo(): PDO
{
    $default = config('database.default');
    config(['database.connections.staff_approval_race_a' => config("database.connections.{$default}")]);
    DB::purge('staff_approval_race_a');
    $pdo = DB::connection('staff_approval_race_a')->getPdo();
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
function staffApprovalRaceParallel(int $count, string $isolation, Closure $work): array
{
    $config = config('database.connections.'.config('database.default'));
    $config['isolation_level'] = strtolower($isolation);
    config(['database.connections.'.STAFF_APPROVAL_RACE_CHILD => $config]);

    $children = [];
    for ($i = 0; $i < $count; $i++) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('staffApprovalRaceParallel: no socket pair');
        }
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('staffApprovalRaceParallel: fork failed');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            staffApprovalRaceChild($pair[1], $i, $work);
        }
        fclose($pair[1]);
        $children[$pid] = $pair[0];
    }
    foreach ($children as $socket) {
        if (fread($socket, 5) !== 'ready') {
            throw new RuntimeException('staffApprovalRaceParallel: a child did not get ready');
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
function staffApprovalRaceChild(mixed $socket, int $number, Closure $work): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $result = 'error: no result';
    try {
        DB::setDefaultConnection(STAFF_APPROVAL_RACE_CHILD);
        DB::connection(STAFF_APPROVAL_RACE_CHILD)->statement("SET lock_timeout = '10s'");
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
function staffApprovalRaceCommitted(Closure $make): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('staff_approval_race_a');
    try {
        return DB::connection('staff_approval_race_a')->transaction($make);
    } finally {
        DB::setDefaultConnection($default);
    }
}

function staffApprovalRaceCleanupSince(PDO $pdo, string $marker): void
{
    $pdo->exec("SET lock_timeout = '0'");
    $pdo->exec('SET session_replication_role = replica');
    // Grants of the roles and permissions made in this test (role_permissions has no id of its own).
    $pdo->prepare('DELETE FROM role_permissions WHERE role_id >= ?::uuid OR permission_id >= ?::uuid')->execute([$marker, $marker]);
    $tables = $pdo->query("SELECT c.relname FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.atttypid = 'uuid'::regtype
        WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        $pdo->prepare("DELETE FROM \"{$table}\" WHERE id >= ?::uuid")->execute([$marker]);
    }
    $pdo->prepare('DELETE FROM staff_profiles WHERE user_id >= ?::uuid')->execute([$marker]);
    $pdo->exec('DELETE FROM personal_access_tokens p WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.id = p.tokenable_id)');
    $pdo->exec('SET session_replication_role = DEFAULT');
}

function staffApprovalRaceValue(PDO $pdo, string $sql, array $params = []): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
}

/** Active users holding an active ADM grant whose second step is enrolled, among $ids. */
function staffApprovalRaceEnrolledAdmins(PDO $pdo, array $ids): int
{
    $in = implode(',', array_fill(0, count($ids), '?'));

    return (int) staffApprovalRaceValue($pdo, "SELECT count(DISTINCT u.id) FROM users u
        JOIN user_roles ur ON ur.user_id = u.id AND ur.revoked_at IS NULL
        JOIN roles r ON r.id = ur.role_id AND r.code = 'ADM'
        JOIN user_two_factor f ON f.user_id = u.id AND f.enabled AND f.enrol_until IS NULL
        WHERE u.status = 'active' AND u.pin_hash IS NOT NULL AND u.id IN ({$in})", $ids);
}

/** @param  list<string>  $roles */
function staffApprovalRaceStaff(array $roles, string $name): User
{
    return staffApprovalRaceCommitted(fn (): User => AccessFixtures::staff($roles, $name));
}

function staffApprovalRaceUser(string $id): User
{
    return User::query()->findOrFail($id);
}

beforeEach(function (): void {
    // The marker first, from the real clock, then the clock frozen at the next whole second: every id the frozen clock
    // makes (the audit rows) then sorts after the marker and the cleanup removes it. Frozen at the start of the current
    // second, with the marker taken after it, those ids sorted before the marker and stayed behind.
    $this->marker = (string) Str::uuid7();
    TestClock::install(CarbonImmutable::now('UTC')->addSecond()->startOfSecond()->format('Y-m-d H:i:s'));
    $this->pdo = staffApprovalRacePdo();
    // The Actions read settings and the catalogue on their own connections: commit both for the test, delete them after
    // the test transaction has rolled back.
    if ((int) staffApprovalRaceValue($this->pdo, 'SELECT count(*) FROM setting_definitions') === 0) {
        staffApprovalRaceCommitted(fn () => (new SettingDefinitionSeeder)->run());
        $pdo = $this->pdo;
        $this->beforeApplicationDestroyed(fn () => $pdo->exec('DELETE FROM setting_definitions'));
    }
    if ((int) staffApprovalRaceValue($this->pdo, 'SELECT count(*) FROM permissions') === 0) {
        staffApprovalRaceCommitted(fn () => (new PermissionCatalogueSeeder)->run());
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
});

afterEach(function (): void {
    if ($this->pdo->inTransaction()) {
        $this->pdo->rollBack();
    }
    staffApprovalRaceCleanupSince($this->pdo, $this->marker);
});

/** A committed pending phone change of admin $target to $phone, asked by admin $requester. */
function staffApprovalRaceAsk(User $requester, User $target, string $phone): StaffApproval
{
    return staffApprovalRaceCommitted(fn (): StaffApproval => app(RequestStaffApproval::class)
        ->phoneChange(staffApprovalRaceUser($requester->id), staffApprovalRaceUser($target->id), $phone, 'Lost SIM'));
}

/** Gives $user a valid number of its own (the texts after a change go to the old number), committed. */
function staffApprovalRacePhoned(User $user, string $e164): User
{
    staffApprovalRaceCommitted(fn () => DB::table('users')->where('id', $user->id)
        ->update(['phone_enc' => encrypt($e164, false), 'phone_hash' => DB::raw("decode('".bin2hex(BlindIndex::of(BlindIndex::PHONE, $e164))."', 'hex')")]));

    return staffApprovalRaceUser($user->id);
}

/** @return array{0: User, 1: User, 2: User, 3: User} requester, target, two approvers: all admins */
function staffApprovalRaceAdmins(): array
{
    $admins = [];
    foreach (['First Admin', 'Target Admin', 'Second Admin', 'Third Admin'] as $n => $name) {
        $admins[] = staffApprovalRacePhoned(staffApprovalRaceStaff(['ADM'], $name), '+880171100000'.$n);
    }

    return $admins;
}

it('Approval: two admins approve the same request at once: one wins, the change is made once', function (string $isolation): void {
    [$requester, $target, $b, $c] = staffApprovalRaceAdmins();
    $approval = staffApprovalRaceAsk($requester, $target, '01922000001');

    $results = staffApprovalRaceParallel(2, $isolation, function (int $child) use ($approval, $b, $c): void {
        app(DecideStaffApproval::class)->approve(staffApprovalRaceUser($child === 0 ? $b->id : $c->id), StaffApproval::query()->findOrFail($approval->id), '01922000001');
    });

    $status = staffApprovalRaceValue($this->pdo, 'SELECT status FROM staff_approvals WHERE id = ?', [$approval->id]);
    $changes = (int) staffApprovalRaceValue($this->pdo, "SELECT count(*) FROM audit_logs WHERE action = 'staff.phone_changed' AND subject_id = ?", [$target->id]);
    $approvedAudits = (int) staffApprovalRaceValue($this->pdo, "SELECT count(*) FROM audit_logs WHERE action = 'staff_approval.approved' AND subject_id = ?", [$approval->id]);
    expect($results)->toBe(['approval_not_open', 'ok'], json_encode($results))
        ->and([$status, $changes, $approvedAudits])->toBe(['approved', 1, 1]);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('Approval: an approve against the requester\'s cancel: exactly one lands, and the number follows it', function (string $isolation): void {
    [$requester, $target, $b] = staffApprovalRaceAdmins();
    $approval = staffApprovalRaceAsk($requester, $target, '01922000002');

    $results = staffApprovalRaceParallel(2, $isolation, function (int $child) use ($approval, $requester, $b): void {
        $row = StaffApproval::query()->findOrFail($approval->id);
        if ($child === 0) {
            app(DecideStaffApproval::class)->approve(staffApprovalRaceUser($b->id), $row, '01922000002');
        } else {
            app(DecideStaffApproval::class)->cancel(staffApprovalRaceUser($requester->id), $row);
        }
    });

    $status = staffApprovalRaceValue($this->pdo, 'SELECT status FROM staff_approvals WHERE id = ?', [$approval->id]);
    $moved = (int) staffApprovalRaceValue($this->pdo, "SELECT count(*) FROM users WHERE id = ? AND encode(phone_hash, 'hex') = ?",
        [$target->id, bin2hex(BlindIndex::of(BlindIndex::PHONE, '+8801922000002'))]);
    expect(implode(' ', $results))->not->toContain('error:')
        ->and(array_count_values($results)['ok'] ?? 0)->toBe(1, json_encode($results))
        ->and(array_count_values($results)['approval_not_open'] ?? 0)->toBe(1, json_encode($results))
        ->and([$status, $moved])->toBeIn([['approved', 1], ['cancelled', 0]]);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('Approval: an approve against another account taking the same number: never two accounts on it', function (string $isolation): void {
    [$requester, $target, $b] = staffApprovalRaceAdmins();
    $ops = staffApprovalRacePhoned(staffApprovalRaceStaff(['OPS'], 'Ops Staff'), '+8801711000009');
    $approval = staffApprovalRaceAsk($requester, $target, '01922000003');

    $results = staffApprovalRaceParallel(2, $isolation, function (int $child) use ($approval, $requester, $ops, $b): void {
        if ($child === 0) {
            app(DecideStaffApproval::class)->approve(staffApprovalRaceUser($b->id), StaffApproval::query()->findOrFail($approval->id), '01922000003');
        } else {
            app(ChangeStaffPhone::class)->handle(staffApprovalRaceUser($requester->id), staffApprovalRaceUser($ops->id), '01922000003', 'New SIM');
        }
    });

    $holders = (int) staffApprovalRaceValue($this->pdo, "SELECT count(*) FROM users WHERE account_kind = 'staff' AND encode(phone_hash, 'hex') = ?",
        [bin2hex(BlindIndex::of(BlindIndex::PHONE, '+8801922000003'))]);
    $status = staffApprovalRaceValue($this->pdo, 'SELECT status FROM staff_approvals WHERE id = ?', [$approval->id]);
    expect(implode(' ', $results))->not->toContain('error:')
        ->and($results)->toContain('ok')
        ->and($results)->toContain('phone_in_use')
        ->and($holders)->toBe(1)
        // The approval that lost stays pending (it never ran); the one that won is approved.
        ->and($status)->toBeIn(['approved', 'pending']);
})->with(['READ COMMITTED', 'REPEATABLE READ']);
