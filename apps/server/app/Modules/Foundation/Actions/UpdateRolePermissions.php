<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Support\AccessGuard;
use App\Modules\Foundation\Support\AccessProblem;
use App\Modules\Foundation\Support\PermissionAliases;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Foundation\Support\PermissionSet;
use App\Modules\Foundation\Support\ProtectedPermissions;
use App\Modules\Foundation\Support\RoleCeiling;
use App\Modules\Foundation\Support\SecurityNotices;
use Illuminate\Support\Facades\DB;

/**
 * Changes the permission set of a role (plan-WP-09 decisions 29 to 33, 55; AD-07, PUT /admin/roles/{role}/permissions).
 * It takes the keys to ADD and the keys to REMOVE with the version of the role the page showed, never a full list, so
 * two admins on two keys never undo each other and a page opened before any change is stale (StaleWrite).
 *
 * Refused, with nothing written: ADM and a role without a login (role_not_editable: fixed by the matrix), a key that is
 * not in the catalogue (unknown_permission), a key in both lists (permission_in_both), a protected change
 * (ProtectedPermissions: protected_permission), a health key beyond the role's ceiling (RoleCeiling:
 * outside_role_ceiling). The two keys of an alias pair are written together. Every check runs again under the role's
 * row lock, so what it decides on is what is stored.
 *
 * A real change moves the role's version (ETag::touch: the grants are child rows the row trigger does not see), writes
 * one audit row with the keys in clear and the reason, flushes the permission cache after commit and tells every
 * admin. Adding a held key or removing a missing one is no change: same version, no audit row. Returns the version.
 */
final class UpdateRolePermissions
{
    public function __construct(
        private readonly AccessGuard $guard,
        private readonly ProtectedPermissions $protected,
        private readonly RoleCeiling $ceiling,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<array-key, string>  $add
     * @param  array<array-key, string>  $remove
     *
     * @throws AccessProblem|StaleWrite
     */
    public function handle(User $actor, Role $role, array $add, array $remove, ?string $version, string $reason): string
    {
        $reason = $this->guard->check($actor, PermissionKeys::ROLES_MANAGE, $reason);
        if ($role->code === 'ADM' || ! $role->has_login) {
            throw new AccessProblem('role_not_editable', 422, 'add');
        }
        $add = PermissionAliases::expand($add);
        $remove = PermissionAliases::expand($remove);
        if (array_intersect($add, $remove) !== []) {
            throw new AccessProblem('permission_in_both', 422, 'add');
        }
        /** @var array<string, string> $ids key => permission id */
        $ids = DB::table('permissions')->whereIn('key', [...$add, ...$remove])->pluck('id', 'key')->map(fn (mixed $id): string => (string) $id)->all();
        if (count($ids) !== count($add) + count($remove)) {
            throw new AccessProblem('unknown_permission', 422, 'add');
        }

        return DB::transaction(function () use ($role, $add, $remove, $version, $reason, $ids): string {
            $current = ETag::check('roles', $role->id, $version);
            $held = $this->held($role->id);
            if ($this->protected->refused($role, $add, $remove) !== null) {
                throw new AccessProblem('protected_permission', 422, 'add');
            }
            $added = array_values(array_diff($add, $held));
            $removed = array_values(array_intersect($remove, $held));
            foreach ($added as $key) {
                if (! $this->ceiling->allows($role, $key)) {
                    throw new AccessProblem('outside_role_ceiling', 422, 'add');
                }
            }
            if ($added === [] && $removed === []) {
                return $current;
            }

            foreach ($added as $key) {
                DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission_id' => $ids[$key]]);
            }
            if ($removed !== []) {
                DB::table('role_permissions')->where('role_id', $role->id)
                    ->whereIn('permission_id', array_map(fn (string $key): string => $ids[$key], $removed))->delete();
            }
            $next = ETag::touch('roles', $role->id);
            $this->audit->audit('role.permissions_changed', $role, [], ['added' => $added, 'removed' => $removed], $reason);
            DB::afterCommit(fn () => app(PermissionSet::class)->flush());
            SecurityNotices::sendToAdminsAfterCommit('security.role_permissions_changed');

            return $next;
        }, 2);
    }

    /** @return list<string> the keys the role holds now */
    private function held(string $roleId): array
    {
        /** @var list<string> $keys */
        $keys = DB::table('role_permissions')->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('role_permissions.role_id', $roleId)->pluck('permissions.key')->map(fn (mixed $key): string => (string) $key)->all();

        return $keys;
    }
}
