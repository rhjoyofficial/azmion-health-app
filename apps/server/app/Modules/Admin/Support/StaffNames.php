<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use Illuminate\Support\Facades\DB;

/** What the office reads as the name of somebody who works here: a doctor or a colleague. A doctor whose data is deleted has none. */
final class StaffNames
{
    /**
     * @param  array<array-key, string|null>  $userIds
     * @return array<string, string> by login; no entry = nothing is known
     */
    public static function of(array $userIds): array
    {
        $ids = array_values(array_unique(array_filter($userIds)));
        if ($ids === []) {
            return [];
        }

        return [
            ...DB::table('doctors')->whereIn('user_id', $ids)->whereNull('erased_at')->pluck('full_name', 'user_id')->all(),
            ...DB::table('staff_profiles')->whereIn('user_id', $ids)->pluck('display_name', 'user_id')->all(),
        ];
    }
}
