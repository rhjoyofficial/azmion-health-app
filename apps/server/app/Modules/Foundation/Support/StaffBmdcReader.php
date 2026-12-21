<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The BMDC number of a staff member as a match key (plan-WP-11 item 9.1): letters and digits only, in upper case, so
 * "A-12345" on the staff profile and "a12345" on a doctor application are the same number. Null without a number.
 */
final class StaffBmdcReader
{
    public function keyFor(User $user): ?string
    {
        $number = DB::table('staff_profiles')->where('user_id', $user->id)->value('bmdc_number');
        if (! is_string($number)) {
            return null;
        }
        $key = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $number));

        return $key === '' ? null : $key;
    }
}
