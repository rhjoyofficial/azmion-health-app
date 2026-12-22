<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Who reads another person's consent history on AD-57 (plan-WP-08 decision 28). The key `accounts.consent_history.read`
 * alone does not say it: patients, doctors and health workers hold it too, for their OWN history (the letter O of the
 * permission matrix). Here only the two letters that reach other people count: an admin (A) reads, operations (R) read
 * with a written reason. A custom role counts as the system role it was copied from. Everybody else is refused.
 */
final class ConsentLogReader
{
    /** Must this staff user write a reason first? Refuses (403) whoever may not read other people's consents at all. */
    public function needsReason(User $staff): bool
    {
        $codes = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->leftJoin('roles as base', 'base.id', '=', 'roles.based_on_role_id')
            ->where('user_roles.user_id', $staff->id)->whereNull('user_roles.revoked_at')->whereNull('user_roles.scope_type')
            ->selectRaw('DISTINCT coalesce(base.code, roles.code) AS code')->pluck('code')->all();
        if (in_array('ADM', $codes, true)) {
            return false;
        }
        if (in_array('OPS', $codes, true)) {
            return true;
        }

        throw new AccessDeniedHttpException;
    }
}
