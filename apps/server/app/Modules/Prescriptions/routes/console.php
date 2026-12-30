<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Prescriptions\Http\Controllers\Admin\OfficePrescriptionController;
use App\Modules\Prescriptions\Http\Controllers\Console\MedicineSearchController;
use App\Modules\Prescriptions\Http\Controllers\Console\OwnPrescriptionController;
use App\Modules\Prescriptions\Http\Controllers\Console\ReportController;
use App\Modules\Prescriptions\Http\Controllers\Console\SignPrescriptionController;
use App\Modules\Prescriptions\Http\Controllers\Console\WritePrescriptionController;
use App\Modules\Prescriptions\Support\RxPermissions;
use Illuminate\Support\Facades\Route;

// WP-17a: the doctor writes, signs, changes, cancels and closes (plan-WP-17, routes). The keys say what a doctor may do at all; whose
// consult it is, RxAccess asks behind every one of them.
Route::prefix('console')->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page'])->name('console.')
    ->whereUuid(['consult', 'prescription', 'chat'])->group(function (): void {
        // Reports that patients sent after a consult (decision 39).
        Route::prefix('reports')->middleware('can:'.RxPermissions::ANSWER_REPORT)->name('reports.')->group(function (): void {
            Route::get('/', [ReportController::class, 'index'])->middleware('throttle:api')->name('index');
            Route::get('{chat}', [ReportController::class, 'show'])->middleware('throttle:api')->name('show');
            Route::post('{chat}/answer', [ReportController::class, 'answer'])->middleware(['throttle:rx_write', Idempotency::class])->name('answer');
        });
        Route::prefix('consults/{consult}')->middleware('can:'.RxPermissions::WRITE)->name('consults.prescription.')->group(function (): void {
            Route::get('prescription', [WritePrescriptionController::class, 'show'])->middleware('throttle:api')->name('show');
            Route::put('prescription', [WritePrescriptionController::class, 'save'])->middleware('throttle:rx_draft')->name('save');
            Route::post('prescription/preview', [WritePrescriptionController::class, 'preview'])->middleware('throttle:rx_draft')->name('preview');
            Route::post('prescription/allergies', [WritePrescriptionController::class, 'allergy'])->middleware('throttle:api')->name('allergies');
        });
        // The own signed paper, also after the days of reading: to stop it (decision 26).
        Route::get('prescriptions/{prescription}', OwnPrescriptionController::class)->middleware(['can:'.RxPermissions::CANCEL, 'throttle:api'])->name('prescriptions.own');
        // What this doctor was warned of about a medicine the patient has shown to them alone (decision 17).
        Route::post('prescriptions/{prescription}/private-warnings', [SignPrescriptionController::class, 'privateWarnings'])->middleware(['can:'.RxPermissions::SIGN, 'throttle:api'])->name('prescriptions.private-warnings');
        Route::get('medicines', MedicineSearchController::class)->middleware(['can:'.RxPermissions::SEARCH, 'throttle:rx_search'])->name('medicines.search');
        // The key first in each line: whoever has none hears "not allowed" before anything is asked of the request.
        Route::post('consults/{consult}/close', [SignPrescriptionController::class, 'close'])->middleware(['can:'.RxPermissions::CLOSE, 'throttle:rx_write', Idempotency::class])->name('consults.close');
        Route::post('prescriptions/{prescription}/sign', [SignPrescriptionController::class, 'sign'])->middleware(['can:'.RxPermissions::SIGN, 'throttle:rx_write', Idempotency::class])->name('prescriptions.sign');
        Route::post('prescriptions/{prescription}/change', [SignPrescriptionController::class, 'change'])->middleware(['can:'.RxPermissions::CHANGE, 'throttle:rx_write', Idempotency::class])->name('prescriptions.change');
        Route::post('prescriptions/{prescription}/cancel', [SignPrescriptionController::class, 'cancel'])->middleware(['can:'.RxPermissions::CANCEL, 'throttle:rx_write', Idempotency::class])->name('prescriptions.cancel');
    });

// A supervisor is a doctor and has no way into the admin area: the two things they do for the office stand here (plan-WP-17 decisions 20
// and 24). The controller asks the role behind the key, because a doctor holds the key to read for the own consults.
Route::prefix('console/office')->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page'])->name('console.office.')
    ->whereUuid(['consult', 'prescription'])->group(function (): void {
        Route::middleware(['can:'.RxPermissions::READ, 'throttle:api'])->name('prescriptions.')->group(function (): void {
            Route::get('prescriptions/{prescription}', [OfficePrescriptionController::class, 'show'])->name('show');
            Route::post('prescriptions/{prescription}/read', [OfficePrescriptionController::class, 'read'])->name('read');
        });
        Route::post('consults/{consult}/close-for-doctor', [OfficePrescriptionController::class, 'closeForDoctor'])
            ->middleware(['can:'.RxPermissions::CLOSE_FOR_DOCTOR, 'step_up', 'throttle:rx_write', Idempotency::class])->name('consults.close-for-doctor');
    });
