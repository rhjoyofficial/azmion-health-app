<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Models\User;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The two questions every row of this module asks before a route or a list may reach it: is this a STAFF login that
 * holds one of these keys, or is the row the login's own? A supervisor holds the roster key as a doctor (letter S in the
 * matrix), so a key alone never opens every row: the account must be a staff account too.
 */
final class DoctorRows
{
    /**
     * The keys that open a doctor's page in the admin panel: the seven of the menu item (AD-12) and the PIN reset.
     *
     * @var list<string>
     */
    public const array ADMIN_SCREEN_KEYS = [
        PermissionKeys::DOCTOR_APPLICATIONS_DECIDE,
        PermissionKeys::DOCTORS_SUSPEND,
        PermissionKeys::DOCTOR_CREDENTIALS_APPROVE,
        PermissionKeys::DOCTOR_SCHEDULES_EDIT_ANY,
        PermissionKeys::DOCTOR_ROSTER_MANAGE,
        PermissionKeys::PAYMENT_SETTINGS_CHANGE,
        PermissionKeys::ROLES_MANAGE,
        PermissionKeys::SECOND_STEP_RESET,
    ];

    public static function staffHolds(?User $user, string ...$keys): bool
    {
        return $user !== null && $user->account_kind === 'staff' && Gate::forUser($user)->any($keys);
    }

    /** The login behind a doctor, for a module that tells the doctor something or asks who is on whose side. Null: there is no such doctor. */
    public static function loginOf(?string $doctorId): ?string
    {
        $login = $doctorId === null ? null : DB::table('doctors')->where('id', $doctorId)->value('user_id');

        return is_string($login) ? $login : null;
    }

    /** The doctor row of this login, as a sub-query of ids: none for a guest, for staff and for an erased application. */
    public static function ownIds(?User $user): Builder
    {
        return DB::table('doctors')->select('id')->where('user_id', $user?->id)->whereNull('erased_at');
    }

    /**
     * The doctor row of this login while it may run a duty: the seat of the supervisor alone is not enough, because a
     * doctor who is suspended or has left keeps it on paper. Every reading and every change by a supervisor asks here.
     */
    public static function supervisingIds(?User $user): Builder
    {
        return ApprovedDoctor::ids($user);
    }
}
