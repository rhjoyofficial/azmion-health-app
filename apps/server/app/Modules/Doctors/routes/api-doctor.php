<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Doctors\Http\Controllers\Api\DutyController;
use App\Modules\Doctors\Http\Controllers\Api\OwnScheduleController;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

// The doctor app (spec/05), below `api/v1`: a signed-in token of the doctor app (`app:doctor`), `throttle:api` and the key
// of the console twin. The lead writes this file from the hand-offs of group D (first half) and E1 (second half).

Route::prefix('doctor/me')->name('api.doctor.')->whereUuid('exception')
    ->middleware(['auth:sanctum', 'token-fresh', CheckAbilities::class.':app:doctor', 'consent-current', 'can:'.PermissionKeys::DOCTOR_SCHEDULE_EDIT_OWN, 'throttle:api'])
    ->group(function (): void {
        Route::get('schedule', [OwnScheduleController::class, 'show'])->name('schedule');
        Route::put('schedule', [OwnScheduleController::class, 'update'])->name('schedule.save');
        Route::get('leaves', [OwnScheduleController::class, 'leaves'])->name('leaves');
        Route::post('leaves', [OwnScheduleController::class, 'addLeave'])->middleware(Idempotency::class)->name('leaves.add');
        Route::delete('leaves/{exception}', [OwnScheduleController::class, 'removeLeave'])->middleware('can:remove,exception')->name('leaves.remove');
    });

// Group E1: the own shifts and the duty switch. `auth-page`: no answer is kept (no-store, R9).
Route::middleware(['auth:sanctum', 'token-fresh', CheckAbilities::class.':app:doctor', 'consent-current'])->name('api.doctor.')->group(function (): void {
    Route::get('doctor/me/shifts', [DutyController::class, 'shifts'])->middleware(['auth-page', 'can:viewOwn,'.DutyShift::class, 'throttle:api'])->name('shifts');
    Route::post('duty/status', [DutyController::class, 'status'])->middleware(['auth-page', 'can:'.PermissionKeys::DUTY_STATUS_SET_OWN, Idempotency::class, 'throttle:api'])->name('duty.status');
});
