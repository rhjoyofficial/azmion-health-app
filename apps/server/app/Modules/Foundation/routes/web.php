<?php

declare(strict_types=1);

use App\Modules\Foundation\Http\Controllers\Web\ActiveRoleController;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\Route;

// Foundation web routes (plan-WP-07): loaded by the FoundationServiceProvider inside the web group (session, CSRF, SetLocale).
// One owner per file; each group adds its routes in its own block.

// Group D (perms): AD-03 role switch for a staff user holding several roles (decision 34).
// lead: surface admin (wrap this group with the admin surface middleware when it exists).
Route::middleware(['auth', 'can:'.PermissionKeys::MENUS_READ_OWN, 'throttle:api'])->group(function (): void {
    Route::post('admin/active-role', ActiveRoleController::class)
        ->defaults('surface', 'admin')
        ->name('admin.active-role');
});
