<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Controllers\Admin;

use App\Core\Audit\AuditTrailReader;
use App\Core\Auth\Contracts\AccountDisplayName;
use App\Core\Http\ListQuery;
use App\Core\Ui\RecordHistoryPage;
use App\Models\User;
use App\Modules\Foundation\Models\Role;
use Illuminate\Http\Request;
use Inertia\Response;

/**
 * The history pages of a role and of a staff account (plan-WP-09 decision 48). Who may call: the routes carry
 * `can:foundation.roles.manage`, the key of the role editor and of the staff detail page; {adminRole} binds any role,
 * {staffUser} staff and partner accounts only (404 for a patient or doctor id, decision 38). A staff account is two
 * audit subjects under one key: its `users` row (invite, roles, phone, lock, PIN) and its `staff_profiles` row (name,
 * title, BMDC); the page shows both as one trail.
 */
final class RecordHistoryController
{
    public function __construct(private readonly AuditTrailReader $trail) {}

    public function role(Request $request, Role $adminRole): Response
    {
        $name = app()->getLocale() === 'bn' ? $adminRole->name_bn : $adminRole->name_en;

        return RecordHistoryPage::render('role', (string) $name, $this->trail->forModel($adminRole, ListQuery::from($request)), '/admin/roles/'.$adminRole->id);
    }

    public function staff(Request $request, User $staffUser, AccountDisplayName $names): Response
    {
        $trail = $this->trail->forSubjects(['users', 'staff_profiles'], $staffUser->id, ListQuery::from($request));

        return RecordHistoryPage::render('staff', $names->for($staffUser), $trail, '/admin/staff/'.$staffUser->id);
    }
}
