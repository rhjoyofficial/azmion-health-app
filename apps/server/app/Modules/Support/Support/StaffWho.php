<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** The staff logins that work today and hold one of these roles: who gets a notice about a message of a patient (plan-WP-15 decisions 22 to 34). */
final class StaffWho
{
    /** @return list<User> */
    public static function all(): array
    {
        return array_values(User::query()->where('account_kind', 'staff')->where('status', 'active')->orderBy('id')->get()->all());
    }

    /**
     * Everybody other than this one who works today and holds the permission now.
     *
     * @return list<User>
     */
    public static function othersWith(string $permission, User $staff): array
    {
        $ids = DB::table('users as u')->where('u.account_kind', 'staff')->where('u.status', 'active')->where('u.id', '<>', $staff->id)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('user_roles as ur')
                ->join('role_permissions as rp', 'rp.role_id', '=', 'ur.role_id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->whereColumn('ur.user_id', 'u.id')->whereNull('ur.revoked_at')->where('p.key', $permission))
            ->pluck('u.id')->all();

        return array_values(User::query()->whereIn('id', $ids)->orderBy('id')->get()->all());
    }

    /** @return list<User> */
    public static function hold(string ...$roles): array
    {
        $ids = DB::table('users as u')->where('u.account_kind', 'staff')->where('u.status', 'active')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')
                ->whereColumn('ur.user_id', 'u.id')->whereNull('ur.revoked_at')->whereIn('r.code', $roles))
            ->pluck('u.id')->all();

        return array_values(User::query()->whereIn('id', $ids)->orderBy('id')->get()->all());
    }
}
