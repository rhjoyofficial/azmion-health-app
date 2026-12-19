<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Support\AccessGuard;
use App\Modules\Foundation\Support\AccessProblem;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a custom role (plan-WP-09 decision 32, DELETE /admin/roles/{role}): never a system role
 * (role_not_deletable); never a role that was ever granted, a revoked grant included (the trail names it), nor one a
 * setting or a scheduled setting change is scoped to (role_in_use, 409). Decided under the role's row lock, which a
 * setting saved for the role takes too (settings_scope_target_guard), so a save and a delete at once never leave a
 * setting naming a gone role; the database's own delete guard backs it. One audit row, then the grants and the role go.
 */
final class DeleteCustomRole
{
    public function __construct(
        private readonly AccessGuard $guard,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws AccessProblem */
    public function handle(User $actor, Role $role, string $reason): void
    {
        $reason = $this->guard->check($actor, PermissionKeys::ROLES_MANAGE, $reason);
        if ($role->is_system) {
            throw new AccessProblem('role_not_deletable', 422, 'role');
        }

        try {
            DB::transaction(function () use ($role, $reason): void {
                $locked = DB::select('UPDATE roles SET updated_at = updated_at WHERE id = ?::uuid RETURNING id', [$role->id]);
                if ($locked === []) {
                    abort(404);
                }
                if ($this->inUse($role->id)) {
                    throw new AccessProblem('role_in_use', 409, 'role');
                }
                $this->audit->audit('role.deleted', $role, ['code' => $role->code, 'name_en' => $role->name_en, 'name_bn' => $role->name_bn], [], $reason);
                DB::table('role_permissions')->where('role_id', $role->id)->delete();
                $role->delete();
            }, 2);
        } catch (QueryException $e) {
            // 23001 restrict_violation (roles_setting_scope_delete_guard), 23503 a grant that came in between.
            if (in_array($e->getCode(), ['23001', '23503'], true)) {
                throw new AccessProblem('role_in_use', 409, 'role');
            }
            throw $e;
        }
    }

    private function inUse(string $roleId): bool
    {
        return DB::table('user_roles')->where('role_id', $roleId)->exists()
            || DB::table('settings')->where('scope_type', 'role')->where('scope_id', $roleId)->exists()
            || DB::table('setting_changes')->where('scope_type', 'role')->where('scope_id', $roleId)->exists();
    }
}
