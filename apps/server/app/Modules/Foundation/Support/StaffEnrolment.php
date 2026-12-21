<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use Illuminate\Support\Facades\DB;

/**
 * Has an account set its second step (the same test as ActiveAdmins::othersThan): two-step on, no open enrolment
 * window, and a PIN (method pin) or an authenticator secret (method totp). An invited account, or one whose second
 * step an admin reset, is not enrolled until its owner sets it (plan-WP-09 decisions 36, 37, review R6).
 */
final class StaffEnrolment
{
    public function isEnrolled(string $userId): bool
    {
        return DB::table('users')->join('user_two_factor', 'user_two_factor.user_id', '=', 'users.id')
            ->where('users.id', $userId)
            ->where('user_two_factor.enabled', true)->whereNull('user_two_factor.enrol_until')
            ->where(fn ($factor) => $factor
                ->where(fn ($pin) => $pin->where('user_two_factor.method', 'pin')->whereNotNull('users.pin_hash'))
                ->orWhere(fn ($totp) => $totp->where('user_two_factor.method', 'totp')->whereNotNull('user_two_factor.secret_enc')))
            ->exists();
    }

    /** Is a staff role given only to an enrolled account: ADM, or any role that holds foundation.roles.manage? */
    public function roleNeedsEnrolment(string $roleId, string $code): bool
    {
        return $code === 'ADM' || DB::table('role_permissions')->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('role_permissions.role_id', $roleId)->where('permissions.key', PermissionKeys::ROLES_MANAGE)->exists();
    }
}
