<?php

declare(strict_types=1);

use App\Modules\Doctors\Http\Controllers\Admin\RosterController;
use App\Modules\Doctors\Http\Controllers\Console\ShiftSwapController;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\Route;

// Group E2, swap and give-up requests (decision 45), on both surfaces. {request} binds only what the reader has a part in:
// the one who asked, the named colleague, the supervisor of the shift, the staff who plan (404 otherwise).
// `auth-page`: no answer is kept by a browser or a proxy (no-store).
Route::prefix('console/shifts/{shift}/swap-requests')->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page'])->name('console.shifts.swaps.')->whereUuid(['shift', 'request'])
    ->group(function (): void {
        $own = 'can:'.PermissionKeys::SHIFT_SWAPS_REQUEST_OWN;
        Route::post('', [ShiftSwapController::class, 'store'])->middleware([$own, 'throttle:api'])->defaults('surface', 'console')->name('store');
        Route::post('{request}/answer', [ShiftSwapController::class, 'answer'])->middleware([$own, 'throttle:api'])->defaults('surface', 'console')->name('answer');
        Route::delete('{request}', [ShiftSwapController::class, 'destroy'])->middleware([$own, 'throttle:api'])->defaults('surface', 'console')->name('destroy');
        Route::post('{request}/decision', [ShiftSwapController::class, 'decide'])
            ->middleware(['can:'.PermissionKeys::DOCTOR_ROSTER_MANAGE, 'throttle:api'])->defaults('surface', 'console')->name('decide');
    });

Route::post('admin/roster/swap-requests/{request}/decision', [RosterController::class, 'decideSwap'])
    ->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page', 'can:'.PermissionKeys::DOCTOR_ROSTER_MANAGE, 'throttle:api'])
    ->whereUuid('request')->defaults('surface', 'admin')->name('admin.roster.swaps.decide');
