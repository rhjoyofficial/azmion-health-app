<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Doctors\Http\Controllers\Api\DutyController;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

// The doctor app (spec/05), below `api/v1`: the WP-07 group of a signed-in token, `surface:doctor_app`, `throttle:api` and
// the key of the console twin. The lead writes this file from the hand-offs of group D (first half) and E1 (second half).

// Group E1: the own shifts and the duty switch.
Route::middleware(['auth:sanctum', 'token-fresh', CheckAbilities::class.':app:doctor'])->name('api.doctor.')->group(function (): void {
    Route::get('doctor/me/shifts', [DutyController::class, 'shifts'])->middleware(['can:viewOwn,'.DutyShift::class, 'throttle:api'])->name('shifts');
    Route::post('duty/status', [DutyController::class, 'status'])->middleware(['can:'.PermissionKeys::DUTY_STATUS_SET_OWN, Idempotency::class, 'throttle:api'])->name('duty.status');
});
