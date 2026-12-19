<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Crypto\BlindIndex;
use App\Core\Http\StaleWrite;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Foundation\Actions\ChangeStaffPhone;
use App\Modules\Foundation\Actions\DeleteCustomRole;
use App\Modules\Foundation\Actions\RevokeRole;
use App\Modules\Foundation\Actions\SetStaffRoles;
use App\Modules\Foundation\Actions\UpdateRolePermissions;
use App\Modules\Foundation\Actions\UpdateStaffProfile;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Models\StaffApproval;
use App\Modules\Foundation\Support\SecondAdminApproval;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;

/*
 * The access races of plan-WP-09 (Proof, decisions 33, 35, 37, 54, 6), at READ COMMITTED and REPEATABLE READ, with real
 * commits: the real Actions in forked children, each on its own connection, released together at a barrier (the
 * RevokeRaceTest pattern; every helper here is prefixed wp09Access, Pest helpers being global functions). Who may act
 * is not under test here: the children run with every catalogue key and a fresh step-up (fakes bound before the fork),
 * so only the database decides. Fixtures are committed through wp09_access_a; every row made is removed at the end by
 * its UUIDv7 key (triggers off for that cleanup session only), the catalogue rows of the run included.
 */

const WP09_ACCESS_CHILD = 'wp09_access_child';

function wp09AccessPdo(): PDO
{
    $default = config('database.default');
    config(['database.connections.wp09_access_a' => config("database.connections.{$default}")]);
    DB::purge('wp09_access_a');
    $pdo = DB::connection('wp09_access_a')->getPdo();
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
function wp09AccessParallel(int $count, string $isolation, Closure $work): array
{
    $config = config('database.connections.'.config('database.default'));
    $config['isolation_level'] = strtolower($isolation);
    config(['database.connections.'.WP09_ACCESS_CHILD => $config]);

    $children = [];
    for ($i = 0; $i < $count; $i++) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('wp09AccessParallel: no socket pair');
        }
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('wp09AccessParallel: fork failed');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            wp09AccessChild($pair[1], $i, $work);
        }
        fclose($pair[1]);
        $children[$pid] = $pair[0];
    }
    foreach ($children as $socket) {
        if (fread($socket, 5) !== 'ready') {
            throw new RuntimeException('wp09AccessParallel: a child did not get ready');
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
function wp09AccessChild(mixed $socket, int $number, Closure $work): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $result = 'error: no result';
    try {
        DB::setDefaultConnection(WP09_ACCESS_CHILD);
        DB::connection(WP09_ACCESS_CHILD)->statement("SET lock_timeout = '10s'");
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
function wp09AccessCommitted(Closure $make): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('wp09_access_a');
    try {
        return DB::connection('wp09_access_a')->transaction($make);
    } finally {
        DB::setDefaultConnection($default);
    }
}

function wp09AccessCleanupSince(PDO $pdo, string $marker): void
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

function wp09AccessValue(PDO $pdo, string $sql, array $params = []): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
}

/** Active users holding an active ADM grant whose second step is enrolled, among $ids. */
function wp09AccessEnrolledAdmins(PDO $pdo, array $ids): int
{
    $in = implode(',', array_fill(0, count($ids), '?'));

    return (int) wp09AccessValue($pdo, "SELECT count(DISTINCT u.id) FROM users u
        JOIN user_roles ur ON ur.user_id = u.id AND ur.revoked_at IS NULL
        JOIN roles r ON r.id = ur.role_id AND r.code = 'ADM'
        JOIN user_two_factor f ON f.user_id = u.id AND f.enabled AND f.enrol_until IS NULL
        WHERE u.status = 'active' AND u.pin_hash IS NOT NULL AND u.id IN ({$in})", $ids);
}

/** @param  list<string>  $roles */
function wp09AccessStaff(array $roles, string $name): User
{
    return wp09AccessCommitted(fn (): User => AccessFixtures::staff($roles, $name));
}

function wp09AccessUser(string $id): User
{
    return User::query()->findOrFail($id);
}

beforeEach(function (): void {
    TestClock::install(CarbonImmutable::now('UTC')->startOfSecond()->format('Y-m-d H:i:s'));
    $this->pdo = wp09AccessPdo();
    $this->marker = (string) Str::uuid7();
    // The Actions read settings and the catalogue on their own connections: commit both for the test, delete them after
    // the test transaction has rolled back.
    if ((int) wp09AccessValue($this->pdo, 'SELECT count(*) FROM setting_definitions') === 0) {
        wp09AccessCommitted(fn () => (new SettingDefinitionSeeder)->run());
        $pdo = $this->pdo;
        $this->beforeApplicationDestroyed(fn () => $pdo->exec('DELETE FROM setting_definitions'));
    }
    if ((int) wp09AccessValue($this->pdo, 'SELECT count(*) FROM permissions') === 0) {
        wp09AccessCommitted(fn () => (new PermissionCatalogueSeeder)->run());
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
    wp09AccessCleanupSince($this->pdo, $this->marker);
});

it('Access: SetStaffRoles taking ADM from the last two admins at once leaves one admin', function (string $isolation): void {
    $x = wp09AccessStaff(['ADM'], 'Admin X');
    $y = wp09AccessStaff(['ADM'], 'Admin Y');
    $versions = [AccessFixtures::rolesVersion($x), AccessFixtures::rolesVersion($y)];

    $results = wp09AccessParallel(2, $isolation, function (int $child) use ($x, $y, $versions): void {
        [$actor, $target] = $child === 0 ? [$y, $x] : [$x, $y];
        app(SetStaffRoles::class)->handle(wp09AccessUser($actor->id), wp09AccessUser($target->id), ['OPS'], $versions[$child], 'Race');
    });

    expect($results)->toBe(['last_admin', 'ok'], json_encode($results))
        ->and(wp09AccessEnrolledAdmins($this->pdo, [$x->id, $y->id]))->toBe(1);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('Access: "X add OPS, remove ADM" against "Y add FIN, remove ADM" on the last two admins: one last_admin, no deadlock', function (string $isolation): void {
    $x = wp09AccessStaff(['ADM'], 'Admin X');
    $y = wp09AccessStaff(['ADM'], 'Admin Y');
    $versions = [AccessFixtures::rolesVersion($x), AccessFixtures::rolesVersion($y)];

    $results = wp09AccessParallel(2, $isolation, function (int $child) use ($x, $y, $versions): void {
        [$actor, $target, $role] = $child === 0 ? [$y, $x, 'OPS'] : [$x, $y, 'FIN'];
        app(SetStaffRoles::class)->handle(wp09AccessUser($actor->id), wp09AccessUser($target->id), [$role], $versions[$child], 'Race');
    });

    expect($results)->toBe(['last_admin', 'ok'], json_encode($results))
        ->and(wp09AccessEnrolledAdmins($this->pdo, [$x->id, $y->id]))->toBe(1);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('Access: ChangeStaffPhone on an admin against a revoke of the other admin leaves one enrolled admin', function (string $isolation): void {
    $x = wp09AccessStaff(['ADM'], 'Admin X');
    $y = wp09AccessStaff(['ADM'], 'Admin Y');
    // The approver holds ADM but has never enrolled, so it does not count as an admin who can sign in.
    $z = wp09AccessStaff(['ADM'], 'Admin Z');
    wp09AccessCommitted(fn () => AccessFixtures::notEnrolled($z, $x));
    // FIX-1: Y's pending request for X's new number, which Z approves (a consent, no longer a named approver id).
    $approvalId = wp09AccessCommitted(function () use ($x, $y): string {
        $approval = new StaffApproval;
        $approval->forceFill(['action' => StaffApproval::PHONE_CHANGE, 'target_user_id' => $x->id, 'requested_by' => $y->id,
            'payload_hash' => BlindIndex::of(BlindIndex::PHONE, '+8801999999999'), 'new_phone_enc' => '+8801999999999', 'reason' => 'Race',
            'status' => 'pending', 'expires_at' => CarbonImmutable::now()->addHour(), 'created_at' => CarbonImmutable::now(),
            'updated_at' => CarbonImmutable::now()])->save();

        return $approval->id;
    });

    $results = wp09AccessParallel(2, $isolation, function (int $child) use ($x, $y, $z, $approvalId): void {
        if ($child === 0) {
            app(ChangeStaffPhone::class)->handle(wp09AccessUser($y->id), wp09AccessUser($x->id), '01999999999', 'Race',
                new SecondAdminApproval($approvalId, wp09AccessUser($z->id), StaffApproval::PHONE_CHANGE));
        } else {
            app(RevokeRole::class)->handle(wp09AccessUser($y->id), 'ADM');
        }
    });

    expect(implode(' ', $results))->not->toContain('error:')
        ->and(array_count_values($results)['ok'] ?? 0)->toBe(1, json_encode($results))
        ->and(wp09AccessEnrolledAdmins($this->pdo, [$x->id, $y->id]))->toBe(1);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('Access: two saves of one role from the same page: the second is stale_write', function (string $isolation): void {
    $actor = wp09AccessStaff(['ADM'], 'Admin');
    $role = Role::query()->where('code', 'OPS')->firstOrFail();
    $version = AccessFixtures::version($role);

    $results = wp09AccessParallel(2, $isolation, function (int $child) use ($actor, $role, $version): void {
        $key = $child === 0 ? 'foundation.backups.read_status' : 'foundation.sample_data.seed';
        app(UpdateRolePermissions::class)->handle(wp09AccessUser($actor->id), Role::query()->findOrFail($role->id), [$key], [], $version, 'Race');
    });

    expect($results)->toBe(['ok', 'stale_write'], json_encode($results));
    // Put OPS back as the matrix has it for the next test (the keys are not OPS's in the matrix).
    $this->pdo->exec("DELETE FROM role_permissions WHERE role_id = '{$role->id}' AND permission_id IN (SELECT id FROM permissions WHERE key IN ('foundation.backups.read_status', 'foundation.sample_data.seed'))");
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('Access: two saves of one staff profile from the same page: the second is stale_write', function (string $isolation): void {
    $actor = wp09AccessStaff(['ADM'], 'Admin');
    $target = wp09AccessStaff(['OPS'], 'Old Name');
    $version = AccessFixtures::profileVersion($target);

    $results = wp09AccessParallel(2, $isolation, function (int $child) use ($actor, $target, $version): void {
        app(UpdateStaffProfile::class)->handle(wp09AccessUser($actor->id), wp09AccessUser($target->id), "Name {$child}", null, $version, 'Race');
    });

    expect($results)->toBe(['ok', 'stale_write'], json_encode($results));
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('Access: a custom role delete against a setting scoped to that role: one wins, never a setting naming a gone role', function (string $isolation): void {
    $actor = wp09AccessStaff(['ADM'], 'Admin');
    $role = wp09AccessCommitted(fn (): Role => AccessFixtures::customRole('FIN', 'FINRACE'));

    $results = wp09AccessParallel(2, $isolation, function (int $child) use ($actor, $role): void {
        if ($child === 0) {
            app(DeleteCustomRole::class)->handle(wp09AccessUser($actor->id), Role::query()->findOrFail($role->id), 'Race');
        } else {
            app(SettingsService::class)->asSystem()->set('sessions.staff_idle_minutes', 20, SettingScope::role($role->id), 'Race');
        }
    });

    $roleLeft = (int) wp09AccessValue($this->pdo, 'SELECT count(*) FROM roles WHERE id = ?', [$role->id]);
    $settings = (int) wp09AccessValue($this->pdo, "SELECT count(*) FROM settings WHERE scope_type = 'role' AND scope_id = ?", [$role->id]);
    expect(implode(' ', $results))->not->toContain('error:')
        ->and(array_count_values($results)['ok'] ?? 0)->toBe(1, json_encode($results))
        ->and([$roleLeft, $settings])->toBeIn([[1, 1], [0, 0]]);
    $this->pdo->exec("SET session_replication_role = replica; DELETE FROM settings WHERE scope_id = '{$role->id}'; DELETE FROM setting_changes WHERE scope_id = '{$role->id}'; SET session_replication_role = DEFAULT");
})->with(['READ COMMITTED', 'REPEATABLE READ']);
