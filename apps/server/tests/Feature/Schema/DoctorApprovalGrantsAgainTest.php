<?php

declare(strict_types=1);

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Support\PermissionSet;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\ConsoleOutput;

/*
 * Migration 011060 after the review (plan-WP-11, "Lead decisions after round 1", R7 point 4, findings L-1 and L-2), and
 * three of its guards no test saw: only a system role loses the keys, the cache is emptied after the commit and not
 * before, and the way down reads the last word on a key whether it was given or taken.
 */

const WP11KF_KEYS = ['doctors.applications.decide', 'doctors.credentials.approve'];

/** The migration as the migrator would run it, and what it wrote to the terminal. */
function wp11kf_migrate(string $way): string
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
    $migration = require database_path('migrations/2026_12_22_011060_take_doctor_approval_from_operations.php');
    $way === 'up' ? $migration->up() : $migration->down();

    return $terminal->text;
}

function wp11kf_operations(): Role
{
    return Role::query()->where('code', 'OPS')->firstOrFail();
}

/** @return list<string> which of the two approval keys the operations role holds */
function wp11kf_held(): array
{
    return DB::table('role_permissions')->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
        ->where('role_id', wp11kf_operations()->id)->whereIn('permissions.key', WP11KF_KEYS)
        ->orderBy('permissions.key')->pluck('permissions.key')->all();
}

/** @param  list<string>  $added */
function wp11kf_audit(array $added): void
{
    app(AuditLogger::class)->audit('role.permissions_changed', wp11kf_operations(), [], ['added' => $added, 'removed' => []], 'An admin decided');
}

/** The database as it was before: the catalogue seeded, and the operations role holding both approval keys. */
beforeEach(function (): void {
    $this->seed(PermissionCatalogueSeeder::class);
    foreach (DB::table('permissions')->whereIn('key', WP11KF_KEYS)->pluck('id') as $id) {
        DB::table('role_permissions')->insertOrIgnore(['role_id' => wp11kf_operations()->id, 'permission_id' => $id]);
    }
    expect(wp11kf_held())->toBe(WP11KF_KEYS);
});

it('names the operations role in the terminal when an admin had given a key to it by hand, and takes it all the same', function (): void {
    $this->actingAs(User::factory()->create());
    wp11kf_audit(['doctors.applications.decide']);
    app('auth')->forgetGuards();

    $said = wp11kf_migrate('up');

    expect(wp11kf_held())->toBe([])
        ->and($said)->toContain('OPS', 'doctors.applications.decide', 'copy of the role')
        ->and($said)->not->toContain('doctors.credentials.approve');
});

it('says nothing about the operations role when no person gave it the keys', function (Closure $before): void {
    $before();

    expect(wp11kf_migrate('up'))->toBe('')
        ->and(wp11kf_held())->toBe([]);
})->with([
    'nobody wrote about them' => [fn (): null => null],
    'the system gave them' => [fn () => wp11kf_audit(WP11KF_KEYS)],
    'a person gave another key' => [function (): void {
        test()->actingAs(User::factory()->create());
        wp11kf_audit(['doctors.doctors.suspend']);
        app('auth')->forgetGuards();
    }],
]);

it('empties the permission cache when it takes nothing: the run before it may have stopped after its commit', function (): void {
    wp11kf_migrate('up');
    $before = Cache::get(PermissionSet::VERSION_KEY);

    expect(wp11kf_migrate('up'))->toBe('')
        ->and(Cache::get(PermissionSet::VERSION_KEY))->not->toBeNull()->not->toBe($before);
});

it('finishes on the second run when the cache did not answer on the first', function (): void {
    $store = Mockery::mock(Repository::class);
    $store->shouldReceive('forever')->once()->andThrow(new RuntimeException('the cache does not answer'));
    $real = app(PermissionSet::class);
    $real->flush();
    $before = Cache::get(PermissionSet::VERSION_KEY);

    app()->instance(PermissionSet::class, new PermissionSet($store));
    expect(fn () => wp11kf_migrate('up'))->toThrow(RuntimeException::class, 'the cache does not answer');
    expect(wp11kf_held())->toBe([])
        ->and(Cache::get(PermissionSet::VERSION_KEY))->toBe($before);

    app()->instance(PermissionSet::class, $real);
    wp11kf_migrate('up');
    expect(Cache::get(PermissionSet::VERSION_KEY))->not->toBe($before);
});

it('empties the cache only after the commit: before it, a request would cache the old grants again', function (string $way): void {
    if ($way === 'down') {
        wp11kf_migrate('up');
    }
    app(PermissionSet::class)->flush();
    $before = Cache::get(PermissionSet::VERSION_KEY);

    // The migrator runs every migration inside a transaction of its own.
    DB::beginTransaction();
    wp11kf_migrate($way);
    $inside = Cache::get(PermissionSet::VERSION_KEY);
    DB::commit();

    expect($inside)->toBe($before)
        ->and(Cache::get(PermissionSet::VERSION_KEY))->not->toBe($before);
})->with(['up', 'down']);

it('touches the operations role only while it is a system role', function (): void {
    // Two guards of the database forbid this state today; the migration does not lean on them.
    DB::statement('ALTER TABLE roles DISABLE TRIGGER USER');
    DB::table('roles')->where('code', 'OPS')->update([
        'is_system' => false, 'based_on_role_id' => DB::table('roles')->where('code', 'ML')->value('id'),
    ]);
    DB::statement('ALTER TABLE roles ENABLE TRIGGER USER');

    wp11kf_migrate('up');

    expect(wp11kf_held())->toBe(WP11KF_KEYS);
});

it('gives nothing back on the way down when the last word on a key is that it was given', function (): void {
    wp11kf_migrate('up');
    // An admin gave the key after the migration; the grant itself is gone without a word in the audit trail.
    wp11kf_audit(['doctors.applications.decide']);

    wp11kf_migrate('down');

    expect(wp11kf_held())->toBe(['doctors.credentials.approve']);
});
