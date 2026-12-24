<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Auth\Contracts\DisplayNamesForKind;
use App\Modules\Doctors\Enums\DoctorStatus;
use Illuminate\Support\Facades\DB;

/**
 * The names of doctor logins (plan-WP-11 decision 47): title and full name. Who was never approved shows the name without
 * the title, and an erased application has no name any more.
 */
final class DoctorDisplayName implements DisplayNamesForKind
{
    private const array WITH_TITLE = [DoctorStatus::Approved->value, DoctorStatus::Suspended->value, DoctorStatus::Left->value];

    public function kind(): string
    {
        return 'doctor';
    }

    public function namesFor(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $names = [];
        $rows = DB::table('doctors')->whereIn('user_id', $userIds)->whereNull('erased_at')->get(['user_id', 'title', 'full_name', 'status']);
        foreach ($rows as $row) {
            $title = in_array($row->status, self::WITH_TITLE, true) ? trim((string) $row->title) : '';
            $names[(string) $row->user_id] = trim($title.' '.$row->full_name);
        }

        return $names;
    }
}
