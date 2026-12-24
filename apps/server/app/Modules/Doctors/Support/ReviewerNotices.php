<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\DB;

/**
 * "Something waits for a reviewer" (plan-WP-11 decisions 17, 47 and 51): an application, a renewal, a profile change. One
 * notice in the app to every active staff login that may decide it, after the commit, with no name in it.
 */
final class ReviewerNotices
{
    public const string TEMPLATE = 'staff.doctor_application_waiting';

    public static function application(): void
    {
        self::toHoldersOf(PermissionKeys::DOCTOR_APPLICATIONS_DECIDE);
    }

    public static function credential(): void
    {
        self::toHoldersOf(PermissionKeys::DOCTOR_CREDENTIALS_APPROVE);
    }

    private static function toHoldersOf(string $key): void
    {
        $holders = DB::table('users as u')->where('u.account_kind', 'staff')->where('u.status', 'active')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('user_roles as ur')
                ->join('role_permissions as rp', 'rp.role_id', '=', 'ur.role_id')
                ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->whereColumn('ur.user_id', 'u.id')->whereNull('ur.revoked_at')->where('p.key', $key))
            ->orderBy('u.id')->pluck('u.id');

        foreach ($holders as $id) {
            DoctorNotices::sendAfterCommit((string) $id, self::TEMPLATE);
        }
    }
}
