<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use Illuminate\Support\Facades\DB;

/** What our people read as the name of a login: a patient, a doctor, a colleague. An erased one has none. */
final class LoginNames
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
            ...DB::table('persons')->whereIn('user_id', $ids)->whereNotNull('display_name')->pluck('display_name', 'user_id')->all(),
            ...DB::table('doctors')->whereIn('user_id', $ids)->whereNull('erased_at')->pluck('full_name', 'user_id')->all(),
            ...DB::table('staff_profiles')->whereIn('user_id', $ids)->pluck('display_name', 'user_id')->all(),
        ];
    }
}
