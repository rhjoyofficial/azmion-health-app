<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Prescriptions\Http\Controllers\Console\MedicineSearchController;
use App\Modules\Prescriptions\Http\Controllers\Console\OwnPrescriptionController;
use App\Modules\Prescriptions\Http\Controllers\Console\SignPrescriptionController;
use App\Modules\Prescriptions\Http\Controllers\Console\WritePrescriptionController;
use App\Modules\Prescriptions\Support\RxPermissions;
use Illuminate\Support\Facades\Route;

// WP-17a: the doctor writes, signs, changes, cancels and closes (plan-WP-17, routes). The keys say what a doctor may do at all; whose
// consult it is, RxAccess asks behind every one of them.
Route::prefix('console')->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page'])->name('console.')
    ->whereUuid(['consult', 'prescription'])->group(function (): void {
        Route::prefix('consults/{consult}')->middleware('can:'.RxPermissions::WRITE)->name('consults.prescription.')->group(function (): void {
            Route::get('prescription', [WritePrescriptionController::class, 'show'])->middleware('throttle:api')->name('show');
            Route::put('prescription', [WritePrescriptionController::class, 'save'])->middleware('throttle:rx_draft')->name('save');
            Route::post('prescription/preview', [WritePrescriptionController::class, 'preview'])->middleware('throttle:rx_draft')->name('preview');
            Route::post('prescription/allergies', [WritePrescriptionController::class, 'allergy'])->middleware('throttle:api')->name('allergies');
        });
        // The own signed paper, also after the days of reading: to stop it (decision 26).
        Route::get('prescriptions/{prescription}', OwnPrescriptionController::class)->middleware(['can:'.RxPermissions::CANCEL, 'throttle:api'])->name('prescriptions.own');
        Route::get('medicines', MedicineSearchController::class)->middleware(['can:'.RxPermissions::SEARCH, 'throttle:rx_search'])->name('medicines.search');
        Route::middleware(['throttle:rx_write', Idempotency::class])->group(function (): void {
            Route::post('consults/{consult}/close', [SignPrescriptionController::class, 'close'])->middleware('can:'.RxPermissions::CLOSE)->name('consults.close');
            Route::post('prescriptions/{prescription}/sign', [SignPrescriptionController::class, 'sign'])->middleware('can:'.RxPermissions::SIGN)->name('prescriptions.sign');
            Route::post('prescriptions/{prescription}/change', [SignPrescriptionController::class, 'change'])->middleware('can:'.RxPermissions::CHANGE)->name('prescriptions.change');
            Route::post('prescriptions/{prescription}/cancel', [SignPrescriptionController::class, 'cancel'])->middleware('can:'.RxPermissions::CANCEL)->name('prescriptions.cancel');
        });
    });
