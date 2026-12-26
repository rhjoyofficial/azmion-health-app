<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The doctor behind a login, while approved (plan-WP-18 decision 42). PersonAccess does not read `doctors.status`, so
 * whatever a doctor reads through a share asks here too: a suspended doctor sees nothing on the next request.
 */
final class ApprovedDoctor
{
    /** The `doctors` id, or null for a login that is no approved doctor. */
    public static function idOf(User $user): ?string
    {
        $id = DB::table('doctors')->where('user_id', $user->id)->where('status', 'approved')->value('id');

        return is_string($id) ? $id : null;
    }
}
