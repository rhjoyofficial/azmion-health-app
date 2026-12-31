<?php

declare(strict_types=1);

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Support\PermissionSet;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\ConsoleOutput;
use Tests\Support\FactorsFixtures;

/*
 * Migration 011060 (plan-WP-11 decision 54, CR-11-11): the two doctor approval keys leave the operations role of a
 * database that was seeded before the matrix changed. PermissionCatalogueSeeder never touches the grants of a key that
 * exists, so without this step every such database keeps them. One time only: what an admin gives later stays.
 */

const WP11K_GRANTS_MIGRATION = 'migrations/2026_12_22_011060_take_doctor_approval_from_operations.php';

const WP11K_APPROVAL_KEYS = ['doctors.applications.decide', 'doctors.credentials.approve'];

/** The migration as the migrator would run it, and what it wrote to the terminal. */
function wp11k_grantsMigration(string $way): string
{
    $terminal = new class extends ConsoleOutput
    {
        public string $text = '';

        protected function doWrite(string $message, bool $newline): void
        {
            $this->text .= $message.($newline ? "\n" : '');
        }
    };
    app()->instance(ConsoleOutput::class, $terminal);

    /** @var Migration $migration */
    $migration = require database_path(WP11K_GRANTS_MIGRATION);
    $way === 'up' ? $migration->up() : $migration->down();

    return $terminal->text;
}

/** @param  list<string>  $keys */
function wp11k_grant(string $roleId, array $keys = WP11K_APPROVAL_KEYS): void
{
    foreach (DB::table('permissions')->whereIn('key', $keys)->pluck('id') as $permissionId) {
        DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
    }
}

/** @return list<string> which of the two approval keys the role holds */
function wp11k_approvalKeysOf(string $code): array
{
    return DB::table('role_permissions')
        ->join('roles', 'roles.id', '=', 'role_permissions.role_id')
        ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
        ->where('roles.code', $code)->whereIn('permissions.key', WP11K_APPROVAL_KEYS)
        ->orderBy('permissions.key')->pluck('permissions.key')->all();
}

function wp11k_roleId(string $code): string
{
    return (string) DB::table('roles')->where('code', $code)->value('id');
}

/** A role an admin made as a copy of a system role. */
function wp11k_copyOf(string $system, string $code, string $name): string
{
    DB::table('roles')->insert([
        'key' => strtolower($code), 'code' => $code, 'account_kind' => 'staff', 'name_en' => $name, 'name_bn' => $name,
        'is_system' => false, 'has_login' => true, 'based_on_role_id' => wp11k_roleId($system),
    ]);

    return wp11k_roleId($code);
}

/** @return list<object{actor_user_id: string|null, after: string, reason: string|null}> the role's audit rows, oldest first */
function wp11k_roleAudits(string $code): array
{
    return DB::table('audit_logs')->where('subject_type', 'roles')->where('subject_id', wp11k_roleId($code))
        ->where('action', 'role.permissions_changed')->orderBy('occurred_at')->orderBy('id')->get(['actor_user_id', 'after', 'reason'])->all();
}

/** The database as it was before: the catalogue seeded, and the operations role holding both approval keys. */
beforeEach(function (): void {
    $this->seed(PermissionCatalogueSeeder::class);
    wp11k_grant(wp11k_roleId('OPS'));
    expect(wp11k_approvalKeysOf('OPS'))->toBe(WP11K_APPROVAL_KEYS);
});

it('takes both approval keys from the operations role and from no other system role', function (): void {
    $others = DB::table('role_permissions')->where('role_id', '!=', wp11k_roleId('OPS'))->count();
    $kept = DB::table('role_permissions')->where('role_id', wp11k_roleId('OPS'))->count() - 2;

    wp11k_grantsMigration('up');

    expect(wp11k_approvalKeysOf('OPS'))->toBe([])
        ->and(wp11k_approvalKeysOf('ML'))->toBe(WP11K_APPROVAL_KEYS)
        ->and(wp11k_approvalKeysOf('ADM'))->toBe(WP11K_APPROVAL_KEYS)
        // Nothing else moved: every other grant of the operations role and of every other role is still there.
        ->and(DB::table('role_permissions')->where('role_id', wp11k_roleId('OPS'))->count())->toBe($kept)
        ->and(DB::table('role_permissions')->where('role_id', '!=', wp11k_roleId('OPS'))->count())->toBe($others);
});

it('leaves a copy an admin made alone and names it in the terminal, and names no role that does not hold a key', function (): void {
    wp11k_grant(wp11k_copyOf('OPS', 'OPSA', 'Doctor <info>approval</info> desk'));
    wp11k_grant(wp11k_copyOf('OPS', 'OPSB', 'Half desk'), ['doctors.credentials.approve']);
    wp11k_copyOf('OPS', 'OPSC', 'Plain desk');
    wp11k_grant(wp11k_copyOf('ML', 'MLX', 'Second medical lead'));

    $said = wp11k_grantsMigration('up');

    expect(wp11k_approvalKeysOf('OPSA'))->toBe(WP11K_APPROVAL_KEYS)
        ->and(wp11k_approvalKeysOf('OPSB'))->toBe(['doctors.credentials.approve'])
        ->and(wp11k_approvalKeysOf('MLX'))->toBe(WP11K_APPROVAL_KEYS)
        // The name as the admin wrote it: a name is no terminal markup.
        ->and($said)->toContain('Doctor <info>approval</info> desk (OPSA)', 'Half desk (OPSB)')
        ->and($said)->not->toContain('Plain desk')
        ->and($said)->not->toContain('Second medical lead');
});

it('makes an open role form stale, and writes one audit row by the system with the keys it took', function (): void {
    $version = ETag::of('roles', wp11k_roleId('OPS'));
    $medicalLead = ETag::of('roles', wp11k_roleId('ML'));

    wp11k_grantsMigration('up');
    $audits = wp11k_roleAudits('OPS');

    expect(ETag::of('roles', wp11k_roleId('OPS')))->not->toBe($version)
        ->and(ETag::of('roles', wp11k_roleId('ML')))->toBe($medicalLead)
        ->and($audits)->toHaveCount(1)
        // No signed-in person: the trail shows such a row as "system".
        ->and($audits[0]->actor_user_id)->toBeNull()
        ->and(json_decode($audits[0]->after, true))->toEqual(['added' => [], 'removed' => WP11K_APPROVAL_KEYS])
        ->and($audits[0]->reason)->toContain('2026_12_22_011060');
});

it('reaches an operations user whose permissions are cached: the next question is answered no', function (): void {
    $user = FactorsFixtures::user(['OPS']);
    app(PermissionSet::class)->flush();
    $before = Cache::get(PermissionSet::VERSION_KEY);
    expect(app(PermissionSet::class)->permissionsFor($user))->toContain(...WP11K_APPROVAL_KEYS);

    wp11k_grantsMigration('up');
    // Another request, with nothing in its memory: only the shared cache is left.
    app()->forgetInstance(PermissionSet::class);

    expect(Cache::get(PermissionSet::VERSION_KEY))->not->toBe($before)
        ->and(array_intersect(WP11K_APPROVAL_KEYS, app(PermissionSet::class)->permissionsFor($user)))->toBe([]);
});

it('changes nothing on a second run, and the seeder after it gives nothing back', function (): void {
    wp11k_grantsMigration('up');
    $version = ETag::of('roles', wp11k_roleId('OPS'));
    $cache = Cache::get(PermissionSet::VERSION_KEY);

    expect(wp11k_grantsMigration('up'))->toBe('')
        ->and(ETag::of('roles', wp11k_roleId('OPS')))->toBe($version)
        // R7 point 4: the cache is emptied all the same, a run before this one may have stopped after its commit.
        ->and(Cache::get(PermissionSet::VERSION_KEY))->not->toBe($cache)
        ->and(wp11k_roleAudits('OPS'))->toHaveCount(1);

    $this->seed(PermissionCatalogueSeeder::class);

    expect(wp11k_approvalKeysOf('OPS'))->toBe([])
        ->and(ETag::of('roles', wp11k_roleId('OPS')))->toBe($version);
});

it('does nothing on a database that was seeded with the new matrix, or not seeded at all', function (bool $seeded): void {
    DB::table('role_permissions')->where('role_id', wp11k_roleId('OPS'))->delete();
    if (! $seeded) {
        // The admin role's grants are never removed (its guard), so an empty catalogue is shown by unknown keys.
        DB::table('permissions')->whereIn('key', WP11K_APPROVAL_KEYS)->update(['key' => DB::raw("key || '.gone'")]);
    }
    $version = ETag::of('roles', wp11k_roleId('OPS'));

    expect(wp11k_grantsMigration('up'))->toBe('')
        ->and(wp11k_grantsMigration('down'))->toBe('')
        ->and(ETag::of('roles', wp11k_roleId('OPS')))->toBe($version)
        ->and(wp11k_roleAudits('OPS'))->toBe([])
        ->and(DB::table('role_permissions')->where('role_id', wp11k_roleId('OPS'))->count())->toBe(0);
})->with(['the new matrix' => [true], 'no catalogue' => [false]]);

it('gives back on the way down exactly what it took, and takes it again on the way up', function (): void {
    DB::table('role_permissions')->where('role_id', wp11k_roleId('OPS'))
        ->whereIn('permission_id', DB::table('permissions')->where('key', 'doctors.credentials.approve')->select('id'))->delete();
    wp11k_grantsMigration('up');
    $version = ETag::of('roles', wp11k_roleId('OPS'));

    wp11k_grantsMigration('down');

    // An admin had already taken the other key: it does not come back.
    expect(wp11k_approvalKeysOf('OPS'))->toBe(['doctors.applications.decide'])
        ->and(ETag::of('roles', wp11k_roleId('OPS')))->not->toBe($version)
        ->and(json_decode(wp11k_roleAudits('OPS')[1]->after, true))->toEqual(['added' => ['doctors.applications.decide'], 'removed' => []]);

    // Down once more: its last word on the key is "given", so there is nothing to give.
    wp11k_grantsMigration('down');
    expect(wp11k_roleAudits('OPS'))->toHaveCount(2);

    wp11k_grantsMigration('up');
    expect(wp11k_approvalKeysOf('OPS'))->toBe([])
        ->and(wp11k_roleAudits('OPS'))->toHaveCount(3);
});

it('gives nothing back when an admin decided about the key after the migration', function (): void {
    wp11k_grantsMigration('up');
    $ops = Role::query()->findOrFail(wp11k_roleId('OPS'));
    // An admin gave the key to the operations role, and took it away again.
    app(AuditLogger::class)->audit('role.permissions_changed', $ops, [], ['added' => ['doctors.applications.decide'], 'removed' => []], 'Needed today');
    app(AuditLogger::class)->audit('role.permissions_changed', $ops, [], ['added' => [], 'removed' => ['doctors.applications.decide']], 'No longer needed');

    wp11k_grantsMigration('down');

    expect(wp11k_approvalKeysOf('OPS'))->toBe(['doctors.credentials.approve']);
});
