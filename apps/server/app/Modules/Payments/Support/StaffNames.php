<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use Illuminate\Support\Facades\DB;

/** The names of colleagues, for the finance pages: who asked for this. */
final class StaffNames
{
    /**
     * @param  iterable<string|null>  $userIds
     * @return array<string, string> login => name; a login that is no colleague is not in it
     */
    public static function of(iterable $userIds): array
    {
        $ids = collect($userIds)->filter()->unique()->values()->all();

        return $ids === [] ? [] : DB::table('staff_profiles')->join('users', 'users.id', '=', 'staff_profiles.user_id')->where('users.account_kind', 'staff')
            ->whereIn('staff_profiles.user_id', $ids)->pluck('staff_profiles.display_name', 'staff_profiles.user_id')->all();
    }
}
