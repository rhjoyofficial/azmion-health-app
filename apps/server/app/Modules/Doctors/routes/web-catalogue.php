<?php

declare(strict_types=1);

// Group C, departments, specialities, fees and fee offers (decisions 25 to 30), on both surfaces.
// Every admin route here: ['auth', 'device-session', 'surface:admin', 'idle', 'can:<key>', 'throttle:api'], below 'admin'.

use App\Modules\Doctors\Http\Controllers\Admin\CatalogueController;
use App\Modules\Doctors\Http\Controllers\Admin\SpecialitiesPageController;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->middleware(['auth', 'device-session', 'surface:admin', 'idle'])->name('admin.')
    ->whereUuid(['department', 'speciality'])
    ->group(function (): void {
        $manage = 'can:'.PermissionKeys::SPECIALITIES_MANAGE;

        Route::get('specialities', SpecialitiesPageController::class)
            ->middleware(['can_any:'.PermissionKeys::SPECIALITIES_MANAGE.','.PermissionKeys::PAYMENT_SETTINGS_CHANGE, 'auth-page', 'throttle:api'])
            ->defaults('surface', 'admin')->name('specialities.index');
        Route::post('departments', [CatalogueController::class, 'storeDepartment'])->middleware([$manage, 'throttle:api'])->defaults('surface', 'admin')->name('departments.store');
        Route::patch('departments/{department}', [CatalogueController::class, 'updateDepartment'])->middleware([$manage, 'throttle:api'])->defaults('surface', 'admin')->name('departments.update');
        Route::post('specialities', [CatalogueController::class, 'storeSpeciality'])->middleware([$manage, 'throttle:api'])->defaults('surface', 'admin')->name('specialities.store');
        Route::patch('specialities/{speciality}', [CatalogueController::class, 'updateSpeciality'])->middleware([$manage, 'throttle:api'])->defaults('surface', 'admin')->name('specialities.update');
    });
