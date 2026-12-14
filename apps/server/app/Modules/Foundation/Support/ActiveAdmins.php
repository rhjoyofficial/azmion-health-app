<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use Illuminate\Support\Facades\DB;

/**
 * The last-admin rule shared by LockAccount and RevokeRole (plan-WP-07 decision 30, R16; C4, B-V6): the system never
 * loses its last active admin. A change that could remove an admin first takes the row locks of every active-ADM
 * holder in id order (the one lock order, no-op UPDATEs through SecondStepLock::lockUser()), so a second change waits
 * and then counts the first one's result; at REPEATABLE READ the waiter gets a serialization error and its
 * DB::transaction($work, 2) runs again on a fresh snapshot.
 */
final class ActiveAdmins
{
    public function __construct(private readonly SecondStepLock $lock) {}

    /** Takes the row locks of every user holding an active ADM grant, in id order. */
    public function lockAll(): void
    {
        foreach ($this->ids() as $adminId) {
            $this->lock->lockUser($adminId);
        }
    }

    /** @return list<string> every user holding an active ADM grant, in id order */
    public function ids(): array
    {
        /** @var list<string> $ids */
        $ids = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('roles.code', 'ADM')->whereNull('user_roles.revoked_at')
            ->distinct()->orderBy('user_roles.user_id')->pluck('user_roles.user_id')
            ->map(fn (mixed $id): string => (string) $id)->all();

        return $ids;
    }

    /** Active users other than $exceptUserId that hold an active ADM grant. */
    public function othersThan(string $exceptUserId): int
    {
        return DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->join('users', 'users.id', '=', 'user_roles.user_id')
            ->where('roles.code', 'ADM')->whereNull('user_roles.revoked_at')
            ->where('users.status', 'active')->where('users.id', '<>', $exceptUserId)
            ->distinct()->count('users.id');
    }
}
