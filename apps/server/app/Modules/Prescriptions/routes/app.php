<?php

declare(strict_types=1);

// The prescriptions in the patient area (plan-WP-17 decision 36 and "Routes"). The list names a person and asks `person:prescriptions`; one
// paper names none, so ShowPrescription reads the person from the paper and asks the same guard. What is hidden from this reader, a draft
// and an unknown id are one 404.

use App\Modules\Prescriptions\Http\Controllers\Web\PrescriptionController;
use App\Modules\Prescriptions\Support\RxPermissions;
use Illuminate\Support\Facades\Route;

Route::prefix('app')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page', 'can:'.RxPermissions::READ])
    ->name('app.')->whereUuid(['person', 'prescription'])->where(['version' => '[1-9][0-9]{0,3}'])->group(function (): void {
        Route::get('people/{person}/prescriptions', [PrescriptionController::class, 'index'])->middleware(['throttle:api', 'person:prescriptions'])->name('people.prescriptions.index');
        Route::prefix('prescriptions')->name('prescriptions.')->group(function (): void {
            Route::get('/', [PrescriptionController::class, 'menu'])->middleware('throttle:api')->name('menu');
            Route::get('{prescription}', [PrescriptionController::class, 'show'])->middleware('throttle:api')->name('show');
            Route::get('{prescription}/versions/{version}', [PrescriptionController::class, 'show'])->middleware('throttle:api')->name('versions.show');
            Route::get('{prescription}/versions/{version}/pdf', [PrescriptionController::class, 'pdf'])->middleware(['signed', 'throttle:rx_pdf'])->name('versions.pdf');
        });
    });
