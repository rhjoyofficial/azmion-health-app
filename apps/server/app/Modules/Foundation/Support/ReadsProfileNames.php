<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use Illuminate\Support\Facades\DB;

/** One query for the profile names of a page of users of the resolver's own kind (DisplayNamesForKind). */
trait ReadsProfileNames
{
    abstract public function kind(): string;

    /**
     * @param  list<string>  $userIds
     * @return array<string, string>
     */
    public function namesFor(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $names = [];
        $rows = DB::table('staff_profiles')->join('users', 'users.id', '=', 'staff_profiles.user_id')
            ->whereIn('staff_profiles.user_id', $userIds)->where('users.account_kind', $this->kind())
            ->get(['staff_profiles.user_id', 'staff_profiles.display_name']);
        foreach ($rows as $row) {
            $names[(string) $row->user_id] = (string) $row->display_name;
        }

        return $names;
    }
}
