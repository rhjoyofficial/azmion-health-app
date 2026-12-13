<?php

declare(strict_types=1);

namespace Database\Seeders\Foundation;

use App\Modules\Foundation\Support\PermissionSet;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The permission catalogue (plan-WP-07 decision 32, R21): reference data from `database/data/permission-matrix.php`,
 * safe in any environment and safe to run again.
 *
 * - A permission the database lacks is inserted, and that NEW row gets its seed grants (letters A, O, S, R) in the
 *   same run.
 * - An existing permission keeps whatever grants an admin gave or took later: the seed never touches its grants again.
 *   Its module, description and health flag follow the file (written only when they differ, so a second run changes
 *   nothing).
 * - A content editor never gets a permission that touches health data (spec/02, RL-10): the run stops before writing.
 * The permission cache version is bumped at the end so no cached set outlives the change.
 */
final class PermissionCatalogueSeeder extends Seeder
{
    /** The column order of `letters` in the matrix file (spec/03 section 3). */
    public const array ROLE_ORDER = ['PAT', 'FAD', 'DEP', 'CG', 'DOC', 'DUT', 'SUP', 'HW', 'PU', 'OPS', 'FIN', 'CE', 'ML', 'ADM', 'APR'];

    /** @return list<array<string, mixed>> the rows of the matrix file */
    public static function matrix(): array
    {
        /** @var list<array<string, mixed>> */
        return require database_path('data/permission-matrix.php');
    }

    /**
     * @param  array<string, mixed>  $row  one matrix row
     * @return list<string> the role codes the row grants (letters A, O, S, R, with or without *)
     */
    public static function grantedRoles(array $row): array
    {
        $letters = explode(' ', (string) $row['letters']);
        if (count($letters) !== count(self::ROLE_ORDER)) {
            throw new LogicException("permission {$row['key']}: letters must hold 15 cells");
        }

        $roles = [];
        foreach (array_combine(self::ROLE_ORDER, $letters) as $code => $letter) {
            if (in_array($letter[0] ?? '', ['A', 'O', 'S', 'R'], true)) {
                $roles[] = $code;
            }
        }

        return $roles;
    }

    public function run(): void
    {
        $matrix = self::matrix();
        foreach ($matrix as $row) {
            if ($row['touches_health_data'] === true && in_array('CE', self::grantedRoles($row), true)) {
                throw new LogicException("permission {$row['key']} touches health data and may not be granted to CE (RL-10)");
            }
        }

        DB::transaction(function () use ($matrix): void {
            /** @var array<string, string> $roleIds code => id */
            $roleIds = DB::table('roles')->whereIn('code', self::ROLE_ORDER)->pluck('id', 'code')->all();

            foreach ($matrix as $row) {
                $values = [
                    'module' => (string) $row['module'],
                    'description' => (string) ($row['spec_action'] ?? $row['description']),
                    'touches_health_data' => (bool) $row['touches_health_data'],
                ];

                // A new row only: ON CONFLICT DO NOTHING returns nothing for a key that already exists.
                $created = DB::table('permissions')->insertOrIgnoreReturning(['key' => $row['key'], ...$values], ['id'], 'key');

                if ($created->isEmpty()) {
                    DB::table('permissions')->where('key', $row['key'])
                        ->where(fn ($q) => $q->where('module', '!=', $values['module'])
                            ->orWhere('description', '!=', $values['description'])
                            ->orWhere('touches_health_data', '!=', $values['touches_health_data']))
                        ->update($values);

                    continue;
                }

                $permissionId = (string) $created->first()->id;
                $grants = array_map(
                    fn (string $code): array => ['role_id' => $roleIds[$code], 'permission_id' => $permissionId],
                    self::grantedRoles($row),
                );
                DB::table('role_permissions')->insertOrIgnore($grants);
            }
        });

        app(PermissionSet::class)->flush();
    }
}
