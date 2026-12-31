<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Controllers\Web;

use App\Core\Auth\Contracts\DoctorsDay;
use App\Core\Auth\Contracts\PickedPerson;
use App\Core\Ui\SharedUiProps;
use App\Core\Ui\StaffHome;
use App\Models\User;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Support\EmergencyReviews;
use App\Modules\Foundation\Support\PermissionSet;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** The surface homes (plan-WP-07 route table): placeholders until their WPs, AD-03 role picker on the admin home. */
final class HomeController
{
    public function patient(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('patient/home', [
            'comingIn' => (string) __('auth.home.signed_in'),
            // plan-WP-08 decision 2 (PA-17): bound by Accounts, which this module may not name.
            'picker' => $user instanceof User && app()->bound(PickedPerson::class) ? app(PickedPerson::class)->picker($request, $user) : null,
        ]);
    }

    public function console(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('console/home', [
            // Bound by DoctorPortal (plan-WP-19 decision 1), which this module may not name. A closure: the page asks for it every ten seconds.
            'day' => fn (): ?array => $user instanceof User && app()->bound(DoctorsDay::class) ? app(DoctorsDay::class)->for($user) : null,
        ]);
    }

    public function admin(Request $request, PermissionSet $permissions, EmergencyReviews $emergencies): Response
    {
        $user = $request->user();
        $held = $user instanceof User ? $permissions->rolesFor($user) : [];
        $active = $request->session()->get(SharedUiProps::ACTIVE_ROLE_SESSION_KEY);
        $column = app()->getLocale() === 'en' ? 'name_en' : 'name_bn';
        $late = $user instanceof User && Gate::forUser($user)->allows(EmergencyReviews::REVIEW) ? $emergencies->lateFor($user) : 0;
        $names = Role::query()->whereIn('code', $held)->pluck($column, 'code');

        return Inertia::render('admin/home', [
            'roles' => array_map(fn (string $code): array => ['code' => $code, 'name' => (string) ($names[$code] ?? $code)], $held),
            'activeRole' => is_string($active) && in_array($active, $held, true) ? $active : null,
            'actions' => ['setActiveRole' => '/admin/active-role'],
            // plan-WP-19 decision 23: red until somebody has looked.
            'lateEmergencies' => $late === 0 ? null : ['count' => $late, 'url' => EmergencyReviews::LIST],
            // Bound by Admin (plan-WP-24), which this module may not name.
            'work' => $user instanceof User && app()->bound(StaffHome::class) ? app(StaffHome::class)->for($user) : null,
        ]);
    }
}
