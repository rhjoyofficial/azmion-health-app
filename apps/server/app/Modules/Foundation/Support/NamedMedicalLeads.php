<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\RuleSets\Contracts\NamedClinicians;
use App\Core\Sample\SampleMode;
use Illuminate\Support\Facades\DB;

/**
 * The real NamedClinicians (plan-WP-09 decisions 15 and 35, review R18): a named medical lead holds an active ML grant
 * on an active account AND carries a BMDC number on the staff profile that does not start with SAMPLE-. Asked fresh
 * every time (no cache): a revoke or a cleared number counts at once.
 */
final class NamedMedicalLeads implements NamedClinicians
{
    public function isNamedMedicalLead(string $userId): bool
    {
        $number = DB::table('staff_profiles')
            ->join('users', 'users.id', '=', 'staff_profiles.user_id')
            ->where('staff_profiles.user_id', $userId)
            ->where('users.status', 'active')
            ->whereExists(fn ($grant) => $grant->selectRaw('1')->from('user_roles')
                ->join('roles', 'roles.id', '=', 'user_roles.role_id')
                ->whereColumn('user_roles.user_id', 'staff_profiles.user_id')
                ->where('roles.code', 'ML')->whereNull('user_roles.revoked_at'))
            ->value('staff_profiles.bmdc_number');

        return is_string($number) && $number !== '' && ! SampleMode::isSampleBmdc($number);
    }
}
