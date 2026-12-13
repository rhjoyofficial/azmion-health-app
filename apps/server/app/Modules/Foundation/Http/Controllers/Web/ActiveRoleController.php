<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Controllers\Web;

use App\Core\Audit\AuditContext;
use App\Core\Ui\SharedUiProps;
use App\Modules\Foundation\Http\Requests\ActiveRoleRequest;
use Illuminate\Http\RedirectResponse;

/**
 * POST /admin/active-role (AD-03, plan-WP-07 decision 34): a staff user with several roles picks the one to work as.
 * It focuses the menu and names the role in audit rows; it never changes the permissions (the union of every active
 * role, spec/03 principle 3), so it writes no audit row of its own.
 */
final class ActiveRoleController
{
    public function __invoke(ActiveRoleRequest $request, AuditContext $audit): RedirectResponse
    {
        $role = $request->role();
        $request->session()->put(SharedUiProps::ACTIVE_ROLE_SESSION_KEY, $role);
        $audit->setActorRole($role);

        return back();
    }
}
