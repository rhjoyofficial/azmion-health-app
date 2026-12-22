<?php

declare(strict_types=1);

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Support\PermissionSet;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\ConsoleOutput;

/*
 * The operations role loses the two doctor approval keys (plan-WP-11 decision 54, CR-11-11): an admin gives them to a
 * chosen operations user on a copy of the role. The matrix says so for a new database; PermissionCatalogueSeeder never
 * touches the grants of a key that exists, so a database seeded before would keep them for good. This step takes them
 * ONE time, on purpose not a seeder rule: what an admin gives after it stays.
 *
 * - Only the system role OPS. A copy an admin made keeps its grants; the copies that hold a key are named in the
 *   terminal, so an admin can look at them.
 * - Together with the grants: the role's version moves (an open role form is stale), one audit row by the system (no
 *   signed-in person) names the keys, and the permission cache version is bumped after the commit.
 * - A database without the old grants (new, or not seeded yet) is not touched.
 *
 * down() gives a key back only when the newest audit row about that key on this role is this migration's own taking:
 * audit rows are never changed or deleted, so they are the proof. When an admin decided about the key later, or when
 * nothing was taken, down() does nothing for it, because giving it would put a right where nobody put it.
 */
return new class extends Migration
{
    private const array KEYS = ['doctors.applications.decide', 'doctors.credentials.approve'];

    /** Also the mark by which down() knows its own audit row: never edit it once this has run anywhere. */
    private const string TAKEN = 'Migration 2026_12_22_011060: doctor approval is given to a chosen operations user on a copy of the role, no longer to the whole operations role.';

    private const string GIVEN_BACK = 'Migration 2026_12_22_011060 rolled back: the operations role gets back what the migration took.';

    public function up(): void
    {
        DB::transaction(function (): void {
            $ops = $this->lockOperations();
            $taken = $ops === null ? [] : $this->held($ops);
            if ($ops === null || $taken === []) {
                return;
            }

            DB::table('role_permissions')->where('role_id', $ops)->whereIn('permission_id', array_keys($taken))->delete();
            $this->record($ops, [], array_values($taken), self::TAKEN);
        });

        $this->nameTheCopies();
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            $ops = $this->lockOperations();
            if ($ops === null) {
                return;
            }

            $given = [];
            foreach (DB::table('permissions')->whereIn('key', self::KEYS)->orderBy('key')->pluck('key', 'id')->all() as $id => $key) {
                if ($this->lastWordIsOurs($ops, (string) $key)
                    && DB::table('role_permissions')->insertOrIgnore(['role_id' => $ops, 'permission_id' => $id]) === 1) {
                    $given[] = (string) $key;
                }
            }
            if ($given !== []) {
                $this->record($ops, $given, [], self::GIVEN_BACK);
            }
        });
    }

    /** The id of the system role, its row locked first (a no-op UPDATE, as every role save does), or null. */
    private function lockOperations(): ?string
    {
        $row = DB::selectOne("UPDATE roles SET updated_at = updated_at WHERE code = 'OPS' AND is_system RETURNING id");

        return $row === null ? null : (string) $row->id;
    }

    /** @return array<string, string> permission id => key, the approval keys the role holds, by key */
    private function held(string $roleId): array
    {
        return DB::table('role_permissions')->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('role_permissions.role_id', $roleId)->whereIn('permissions.key', self::KEYS)
            ->orderBy('permissions.key')->pluck('permissions.key', 'permissions.id')
            ->mapWithKeys(fn (mixed $key, mixed $id): array => [(string) $id => (string) $key])->all();
    }

    /**
     * @param  list<string>  $added
     * @param  list<string>  $removed
     */
    private function record(string $roleId, array $added, array $removed, string $reason): void
    {
        ETag::touch('roles', $roleId);
        app(AuditLogger::class)->audit('role.permissions_changed', Role::query()->findOrFail($roleId), [], ['added' => $added, 'removed' => $removed], $reason);
        DB::afterCommit(fn () => app(PermissionSet::class)->flush());
    }

    /** Is the newest audit row that names this key on this role the one up() wrote when it took the key? */
    private function lastWordIsOurs(string $roleId, string $key): bool
    {
        $last = DB::selectOne(
            "SELECT reason FROM audit_logs
              WHERE subject_type = 'roles' AND subject_id = ?::uuid AND action = 'role.permissions_changed'
                AND (jsonb_exists(after -> 'added', ?) OR jsonb_exists(after -> 'removed', ?))
              ORDER BY occurred_at DESC, id DESC LIMIT 1",
            [$roleId, $key, $key],
        );

        return $last !== null && $last->reason === self::TAKEN;
    }

    private function nameTheCopies(): void
    {
        /** @var list<object{code: string, name_en: string}> $copies */
        $copies = DB::select(
            "SELECT r.code, r.name_en FROM roles r JOIN roles o ON o.id = r.based_on_role_id AND o.code = 'OPS'
              WHERE EXISTS (SELECT 1 FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id
                             WHERE rp.role_id = r.id AND p.key = ANY(?::text[]))
              ORDER BY r.code",
            ['{'.implode(',', self::KEYS).'}'],
        );
        if ($copies === []) {
            return;
        }

        $names = implode(', ', array_map(fn (object $role): string => "{$role->name_en} ({$role->code})", $copies));
        app(ConsoleOutput::class)->writeln(OutputFormatter::escape("Doctor approval stays with these copies of the operations role, an admin decides: {$names}"));
    }
};
