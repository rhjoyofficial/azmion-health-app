<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Prescriptions\Http\Controllers\Admin\OfficePrescriptionController;
use App\Modules\Prescriptions\Support\RxPermissions;
use Illuminate\Support\Facades\Route;

// WP-17a: what the office does for a doctor who cannot (plan-WP-17 decisions 24 and 26), with a fresh second step.
Route::prefix('admin')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page', 'step_up', 'throttle:rx_write', Idempotency::class])->name('admin.')
    ->whereUuid(['consult', 'prescription'])->group(function (): void {
        Route::post('consults/{consult}/close-for-doctor', [OfficePrescriptionController::class, 'closeForDoctor'])
            ->middleware('can:'.RxPermissions::CLOSE_FOR_DOCTOR)->defaults('surface', 'admin')->name('consults.close-for-doctor');
        Route::post('prescriptions/{prescription}/cancel', [OfficePrescriptionController::class, 'cancel'])
            ->middleware('can:'.RxPermissions::CANCEL)->defaults('surface', 'admin')->name('prescriptions.cancel');
    });
