<?php

declare(strict_types=1);

// Group C, the public reads GET /api/v1/specialities, /doctors and /doctors/{id} (decision 48). Loaded in the `api` group
// below `api/v1`; `throttle:public`. A guest may ask, so each address stands on the public list of RouteCoverageTest.

use App\Modules\Doctors\Http\Controllers\Api\PublicDoctorController;
use Illuminate\Support\Facades\Route;

Route::middleware('throttle:public')->name('api.v1.')->group(function (): void {
    Route::get('specialities', [PublicDoctorController::class, 'specialities'])->name('specialities.index');
    Route::get('doctors', [PublicDoctorController::class, 'index'])->name('doctors.index');
    Route::get('doctors/{id}', [PublicDoctorController::class, 'show'])->name('doctors.show');
});
