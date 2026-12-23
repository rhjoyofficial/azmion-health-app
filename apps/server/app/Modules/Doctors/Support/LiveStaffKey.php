<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Who holds a key at this moment, read from the tables (review of W11-B, M4 and L8). The Gate answers from a set it keeps for
 * minutes: right for the first question of a request, but not for the one behind a lock, where somebody may have waited while
 * the role was taken away, and not for a colleague who gave a first approval days ago.
 */
final class LiveStaffKey
{
    public static function holds(string $userId, string $key): bool
    {
        return self::among([$userId], $key) !== [];
    }

    /**
     * @param  list<string>  $userIds
     * @return list<string> those who are active staff and hold the key
     */
    public static function among(array $userIds, string $key): array
    {
        return array_values(DB::table('users as u')->whereIn('u.id', $userIds)->where('u.account_kind', 'staff')->where('u.status', 'active')
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('user_roles as ur')
                ->join('role_permissions as rp', 'rp.role_id', '=', 'ur.role_id')
                ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->whereColumn('ur.user_id', 'u.id')->whereNull('ur.revoked_at')->where('p.key', $key))
            ->orderBy('u.id')->pluck('u.id')->map(fn (mixed $id): string => (string) $id)->all());
    }
}
