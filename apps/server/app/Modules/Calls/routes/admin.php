<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Calls\Http\Controllers\Admin\OfficeConsultController;
use App\Modules\Calls\Support\CallPermissions;
use Illuminate\Support\Facades\Route;

// The calls for the office (plan-WP-16, routes). Two keys: who reads the numbers of a line, and who answers for a patient. `waiting` stands
// before the address with an id in it.
Route::prefix('admin/consults')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page', 'throttle:api'])
    ->name('admin.consults.')->whereUuid('consult')->group(function (): void {
        Route::middleware('can:'.BookingPermissions::NO_SHOW_OVERRIDE)->group(function (): void {
            Route::get('waiting', [OfficeConsultController::class, 'waiting'])->name('waiting');
            Route::post('{consult}/enough', [OfficeConsultController::class, 'enough'])->middleware(Idempotency::class)->name('enough');
        });
        Route::middleware('can:'.CallPermissions::QUALITY)->group(function (): void {
            Route::get('/', [OfficeConsultController::class, 'index'])->name('index');
            Route::get('{consult}/call', [OfficeConsultController::class, 'show'])->name('show');
        });
    });
