<?php

declare(strict_types=1);

use App\Modules\Accounts\Http\Controllers\Admin\AccountLookupController;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\Route;

// Accounts admin routes (plan-WP-08 Routes): loaded by the AccountsServiceProvider inside the web group (session, CSRF,
// SetLocale). Web routes of the admin panel only: there is no /api/v1/admin route. Every route is signed in on the admin
// surface and carries `can:<key>` and its limiter. Each group adds its routes in its own block.

// WP-08 group D2 (support): AD-09, the patient account look-up (decision 36). The search is a POST and leads to a GET
// under a short-lived id of the session; {user} is read by the controller, patient accounts only (404 for any other kind).
Route::prefix('admin/accounts')->middleware(['auth', 'device-session', 'surface:admin', 'idle'])->name('admin.accounts.')
    ->whereUuid(['user'])->group(function (): void {
        $lookup = 'can:'.AccountLookupController::KEY;

        Route::get('/', [AccountLookupController::class, 'index'])->middleware([$lookup, 'throttle:api'])->defaults('surface', 'admin')->name('index');
        Route::post('search', [AccountLookupController::class, 'search'])->middleware([$lookup, 'throttle:patient_lookup'])->defaults('surface', 'admin')->name('search');
        Route::get('lookups/{lookup}', [AccountLookupController::class, 'show'])->middleware([$lookup, 'throttle:api'])->defaults('surface', 'admin')->name('lookups.show');
        Route::get('lookups/{lookup}/history', [AccountLookupController::class, 'history'])->middleware([$lookup, 'throttle:patient_lookup'])->defaults('surface', 'admin')->name('lookups.history');
        Route::post('{user}/lock', [AccountLookupController::class, 'lock'])->middleware(['can:'.PermissionKeys::USERS_LOCK, 'throttle:api'])->defaults('surface', 'admin')->name('lock');
        Route::post('{user}/unlock', [AccountLookupController::class, 'unlock'])->middleware(['can:'.PermissionKeys::USERS_UNLOCK, 'throttle:api'])->defaults('surface', 'admin')->name('unlock');
        Route::post('{user}/sign-out-all', [AccountLookupController::class, 'signOutAll'])->middleware([$lookup, 'throttle:api'])->defaults('surface', 'admin')->name('sign-out-all');
    });
