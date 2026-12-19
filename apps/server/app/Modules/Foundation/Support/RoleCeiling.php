<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Modules\Foundation\Models\Role;
use Illuminate\Support\Facades\DB;

/**
 * The ceiling of a role (plan-WP-09 decision 55, review R10): a key that touches health data may be added only where
 * the matrix cell of that key for the role grants (A, O, S or R). A custom role is measured by the system role it goes
 * back to (roles.based_on_role_id). A key that touches no health data is never limited here (the named case of the
 * two doctor approval keys, plan-WP-11 item 9.2); the protected keys are ProtectedPermissions.
 */
final class RoleCeiling
{
    /** Role order of the matrix letters (database/data/permission-matrix.php). */
    private const array ROLE_ORDER = ['PAT', 'FAD', 'DEP', 'CG', 'DOC', 'DUT', 'SUP', 'HW', 'PU', 'OPS', 'FIN', 'CE', 'ML', 'ADM', 'APR'];

    /** @var array<string, array{health: bool, grants: list<string>}>|null key => health flag and the codes the matrix grants */
    private ?array $cells = null;

    /** @var array<string, string> role id => the system role code it is measured by */
    private array $systemCodes = [];

    public function allows(Role $role, string $key): bool
    {
        $cell = $this->cells()[$key] ?? null;
        if ($cell === null) {
            return false;
        }
        if (! $cell['health']) {
            return true;
        }

        return in_array($this->systemCode($role), $cell['grants'], true);
    }

    /** Does this key touch health data (the catalogue's flag)? */
    public function touchesHealthData(string $key): bool
    {
        return $this->cells()[$key]['health'] ?? true;
    }

    private function systemCode(Role $role): string
    {
        if ($role->is_system) {
            return (string) $role->code;
        }

        return $this->systemCodes[$role->id] ??= (string) DB::table('roles')->where('id', $role->getAttribute('based_on_role_id'))->value('code');
    }

    /** @return array<string, array{health: bool, grants: list<string>}> */
    private function cells(): array
    {
        if ($this->cells !== null) {
            return $this->cells;
        }
        /** @var list<array{key: string, touches_health_data: bool, letters: string}> $rows */
        $rows = require database_path('data/permission-matrix.php');
        $cells = [];
        foreach ($rows as $row) {
            $letters = array_combine(self::ROLE_ORDER, explode(' ', $row['letters']));
            $grants = array_keys(array_filter($letters, fn (string $letter): bool => in_array($letter[0], ['A', 'O', 'S', 'R'], true)));
            $cells[$row['key']] = ['health' => $row['touches_health_data'], 'grants' => $grants];
        }

        return $this->cells = $cells;
    }
}
