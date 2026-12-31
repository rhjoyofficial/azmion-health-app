<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Modules\Foundation\Models\Role;
use Illuminate\Support\Facades\DB;

/**
 * Keys a permission-set save may never change on a role (plan-WP-09 decision 31):
 * (a) the four sign-in keys, foundation.roles.manage and foundation.retention.release are frozen both ways on every role (a custom role keeps
 *     exactly the sign-in keys it was copied with; who may edit roles or release a deletion is decided by the matrix only);
 * (b) foundation.menus.read_own is never removed;
 * (c) the patients' statutory rights stay on the patient-side roles.
 * Only a real change counts: adding a key the role holds, or removing one it lacks, is no change.
 */
final class ProtectedPermissions
{
    /** @var list<string> */
    public const array FROZEN = [
        'web.sign_in.patient', 'web.sign_in.doctor_app', 'web.sign_in.console', 'web.sign_in.admin', 'foundation.roles.manage',
        'foundation.retention.release',
    ];

    /** @var list<string> */
    public const array NEVER_REMOVED = ['foundation.menus.read_own'];

    /** @var array<string, list<string>> key => system role codes it is never removed from */
    public const array STATUTORY = [
        'accounts.consent.manage_own' => ['PAT', 'FAD', 'CG'],
        'accounts.data_rights.request_own' => ['PAT', 'FAD', 'CG'],
        'accounts.ai_listening.withdraw' => ['PAT', 'FAD'],
    ];

    /**
     * The first key of this save that a rule protects, or null.
     *
     * @param  array<array-key, string>  $add
     * @param  array<array-key, string>  $remove
     * @param  list<string>|null  $held  the keys the role holds, when the caller has read them already
     */
    public function refused(Role $role, array $add, array $remove, ?array $held = null): ?string
    {
        $held ??= $this->held($role);
        foreach (PermissionAliases::expand($add) as $key) {
            if (! in_array($key, $held, true) && in_array($key, self::FROZEN, true)) {
                return $key;
            }
        }
        foreach (PermissionAliases::expand($remove) as $key) {
            if (! in_array($key, $held, true)) {
                continue;
            }
            if (in_array($key, self::FROZEN, true) || in_array($key, self::NEVER_REMOVED, true)) {
                return $key;
            }
            if ($role->is_system && in_array($role->code, self::STATUTORY[$key] ?? [], true)) {
                return $key;
            }
        }

        return null;
    }

    /** @return list<string> */
    private function held(Role $role): array
    {
        /** @var list<string> $keys */
        $keys = DB::table('role_permissions')->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('role_permissions.role_id', $role->id)->pluck('permissions.key')->map(fn (mixed $key): string => (string) $key)->all();

        return $keys;
    }
}
