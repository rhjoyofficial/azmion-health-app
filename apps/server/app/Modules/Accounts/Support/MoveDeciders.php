<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Models\User;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The staff who may check, approve or refuse a support number move: an active account whose live role is one of ROLES and
 * holds the key (plan-WP-08 decisions 37 and 40, O4): the key given to any other role opens nothing. Read from the tables on every call, never from the cached permission set, so an Action that
 * asks under the request's lock sees a role taken away a moment ago.
 */
final class MoveDeciders
{
    public const string KEY = 'accounts.phone_move.approve';

    /** @var list<string> */
    public const array ROLES = ['OPS', 'ADM'];

    /** @return Collection<int, User> */
    public static function all(): Collection
    {
        return self::query()->orderBy('id')->get();
    }

    public static function mayDecide(string $userId): bool
    {
        return self::query()->whereKey($userId)->exists();
    }

    /** The staff member may decide, and holds the admin role: what a disputed account needs (MoveHistory). */
    public static function mayDecideAsAdmin(string $userId): bool
    {
        return self::mayDecide($userId) && self::isAdmin($userId);
    }

    /** The staff member may decide, and may lift a lock: what the approval of a way back does. */
    public static function mayReturn(string $userId): bool
    {
        return self::mayDecide($userId) && self::query(PermissionKeys::USERS_UNLOCK)->whereKey($userId)->exists();
    }

    /** An active account with the admin role. */
    public static function isAdmin(string $userId): bool
    {
        return User::query()->whereKey($userId)->where('status', 'active')->whereIn('id', fn ($admins) => $admins->select('user_roles.user_id')->from('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('roles.code', 'ADM')->whereNull('user_roles.revoked_at'))->exists();
    }

    /** @return Builder<User> */
    private static function query(string $key = self::KEY): Builder
    {
        return User::query()->where('status', 'active')->whereIn('id', fn ($holders) => $holders->select('user_roles.user_id')->from('user_roles')
            ->join('role_permissions', 'role_permissions.role_id', '=', 'user_roles.role_id')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')->whereIn('roles.code', self::ROLES)
            ->where('permissions.key', $key)->whereNull('user_roles.revoked_at'));
    }
}
