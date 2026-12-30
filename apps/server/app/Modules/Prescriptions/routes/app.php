<?php

declare(strict_types=1);

// The prescriptions in the patient area (plan-WP-17 decision 36 and "Routes"). The list names a person and asks `person:prescriptions`; one
// paper names none, so ShowPrescription reads the person from the paper and asks the same guard. What is hidden from this reader, a draft
// and an unknown id are one 404.

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Prescriptions\Http\Controllers\Web\OwnMedicineController;
use App\Modules\Prescriptions\Http\Controllers\Web\PrescriptionController;
use App\Modules\Prescriptions\Http\Controllers\Web\ReportController;
use App\Modules\Prescriptions\Support\RxPermissions;
use Illuminate\Support\Facades\Route;

Route::prefix('app')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page', 'can:'.RxPermissions::READ])
    ->name('app.')->whereUuid(['person', 'prescription', 'reminder', 'conflict', 'consult', 'chat'])->where(['version' => '[1-9][0-9]{0,3}'])->group(function (): void {
        Route::get('people/{person}/prescriptions', [PrescriptionController::class, 'index'])->middleware(['throttle:api', 'person:prescriptions'])->name('people.prescriptions.index');
        // What the patient's side does with it: each Action reads the person from the row and asks for the right itself.
        Route::middleware(Idempotency::class)->group(function (): void {
            Route::post('prescriptions/{prescription}/start', [OwnMedicineController::class, 'start'])->middleware('throttle:api')->name('prescriptions.start');
            Route::patch('medicine-reminders/{reminder}', [OwnMedicineController::class, 'reminder'])->middleware('throttle:api')->name('medicine-reminders.update');
            Route::post('private-conflicts/{conflict}/read', [OwnMedicineController::class, 'read'])->middleware('throttle:api')->name('private-conflicts.read');
            Route::post('private-conflicts/{conflict}/show', [OwnMedicineController::class, 'show'])->middleware('throttle:rx_show')->name('private-conflicts.show');
            Route::post('consults/{consult}/report', [ReportController::class, 'store'])->middleware('throttle:api')->name('consults.report.store');
        });
        // A report after a consult: free, until the window of the consult ends (decision 39).
        Route::get('consults/{consult}/report', [ReportController::class, 'create'])->middleware('throttle:api')->name('consults.report.create');
        Route::get('reports/{chat}', [ReportController::class, 'show'])->middleware('throttle:api')->name('reports.show');
        Route::prefix('prescriptions')->name('prescriptions.')->group(function (): void {
            Route::get('/', [PrescriptionController::class, 'menu'])->middleware('throttle:api')->name('menu');
            Route::get('{prescription}', [PrescriptionController::class, 'show'])->middleware('throttle:api')->name('show');
            Route::get('{prescription}/versions/{version}', [PrescriptionController::class, 'show'])->middleware('throttle:api')->name('versions.show');
            Route::get('{prescription}/versions/{version}/pdf', [PrescriptionController::class, 'pdf'])->middleware(['signed', 'throttle:rx_pdf'])->name('versions.pdf');
        });
    });
