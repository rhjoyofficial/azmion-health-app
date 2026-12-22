<?php

declare(strict_types=1);

use App\Modules\Accounts\Http\Controllers\Admin\DataRequestController;
use App\Modules\Accounts\Http\Controllers\Admin\LegalHoldController;
use App\Modules\Accounts\Policies\LegalHoldPolicy;
use App\Modules\Accounts\Support\DataRequests;
use Illuminate\Support\Facades\Route;

// Accounts admin routes (plan-WP-08 Routes): loaded by the AccountsServiceProvider inside the web group (session, CSRF,
// SetLocale). Web routes of the admin panel only: there is no /api/v1/admin route. Every route is signed in on the admin
// surface and carries `can:<key>` and its limiter. Each group adds its routes in its own block.

// WP-08 group D1 (rights): AD-23, the data rights queue (decision 35). {req} is read by the controller: 404 for a request
// the reader does not reach (DataRightsRequestPolicy). The run of a deletion is group F's route.
Route::prefix('admin/data-requests')->middleware(['auth', 'device-session', 'surface:admin', 'idle'])->name('admin.data-requests.')
    ->whereUuid(['req'])->group(function (): void {
        $process = ['can:'.DataRequests::PROCESS, 'throttle:api'];

        Route::get('/', [DataRequestController::class, 'index'])->middleware($process)->defaults('surface', 'admin')->name('index');
        Route::post('/', [DataRequestController::class, 'store'])->middleware($process)->defaults('surface', 'admin')->name('store');
        Route::get('{req}', [DataRequestController::class, 'show'])->middleware($process)->defaults('surface', 'admin')->name('show');
        Route::patch('{req}', [DataRequestController::class, 'update'])->middleware($process)->defaults('surface', 'admin')->name('update');
        Route::get('{req}/history', [DataRequestController::class, 'history'])->middleware($process)->defaults('surface', 'admin')->name('history');
    });

// WP-08 group D1 (rights): legal holds (decision 34), admins only (LegalHoldPolicy). Both writes ask a fresh step-up.
Route::prefix('admin/legal-holds')->middleware(['auth', 'device-session', 'surface:admin', 'idle'])->name('admin.legal-holds.')
    ->whereUuid(['hold'])->group(function (): void {
        $manage = ['can:'.LegalHoldPolicy::KEY, 'throttle:api'];

        Route::get('/', [LegalHoldController::class, 'index'])->middleware($manage)->defaults('surface', 'admin')->name('index');
        Route::post('/', [LegalHoldController::class, 'store'])->middleware([...$manage, 'step_up'])->defaults('surface', 'admin')->name('store');
        Route::delete('{hold}', [LegalHoldController::class, 'destroy'])->middleware([...$manage, 'step_up'])->defaults('surface', 'admin')->name('destroy');
    });
