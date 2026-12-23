<?php

declare(strict_types=1);

// Group C, departments, specialities, fees and fee offers (decisions 25 to 30), on both surfaces.
// Every admin route here: ['auth', 'device-session', 'surface:admin', 'idle', 'can:<key>', 'throttle:api'], below 'admin'.

use App\Modules\Doctors\Http\Controllers\Admin\CatalogueController;
use App\Modules\Doctors\Http\Controllers\Admin\SpecialitiesPageController;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Payments\Http\Controllers\Admin\DoctorFeeOfferController;
use App\Modules\Payments\Http\Controllers\Admin\FeeController;
use App\Modules\Payments\Http\Controllers\Console\OwnFeeOfferController;
use App\Modules\Payments\Models\DoctorFeeOffer;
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

// Prices and the office side of the fee offers: the key of the payment settings and the PIN again, every time.
Route::prefix('admin')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'can:'.PermissionKeys::PAYMENT_SETTINGS_CHANGE, 'step_up', 'throttle:api'])->name('admin.')
    ->whereUuid(['speciality', 'doctor', 'fee', 'offer'])
    ->group(function (): void {
        Route::post('specialities/{speciality}/fees', [FeeController::class, 'storeForSpeciality'])->defaults('surface', 'admin')->name('specialities.fees.store');
        Route::delete('specialities/{speciality}/fees/{fee}', [FeeController::class, 'destroyOfSpeciality'])->defaults('surface', 'admin')->name('specialities.fees.destroy');
        Route::post('doctors/{doctor}/fees', [FeeController::class, 'storeForDoctor'])->defaults('surface', 'admin')->name('doctors.fees.store');
        Route::delete('doctors/{doctor}/fees/{fee}', [FeeController::class, 'destroyOfDoctor'])->defaults('surface', 'admin')->name('doctors.fees.destroy');
        Route::post('doctors/{doctor}/fee-offers', [DoctorFeeOfferController::class, 'store'])->defaults('surface', 'admin')->name('doctors.fee-offers.store');
        Route::post('doctors/{doctor}/fee-offers/{offer}/answer', [DoctorFeeOfferController::class, 'answer'])->defaults('surface', 'admin')->name('doctors.fee-offers.answer');
        Route::delete('doctors/{doctor}/fee-offers/{offer}', [DoctorFeeOfferController::class, 'destroy'])->defaults('surface', 'admin')->name('doctors.fee-offers.destroy');
    });

// The doctor's side, open to an applicant too: DoctorFeeOfferPolicy asks for the own doctor row and for no role.
Route::prefix('console/fee-offers')->middleware(['auth', 'device-session', 'surface:console', 'idle'])->name('console.')
    ->whereUuid('offer')
    ->group(function (): void {
        Route::get('/', [OwnFeeOfferController::class, 'index'])->middleware(['can:viewOwn,'.DoctorFeeOffer::class, 'auth-page', 'throttle:api'])->defaults('surface', 'console')->name('fee-offers');
        Route::post('/', [OwnFeeOfferController::class, 'store'])->middleware(['can:propose,'.DoctorFeeOffer::class, 'throttle:api'])->defaults('surface', 'console')->name('fee-offers.store');
        Route::post('{offer}/answer', [OwnFeeOfferController::class, 'answer'])->middleware(['can:answer,offer', 'throttle:api'])->defaults('surface', 'console')->name('fee-offers.answer');
        Route::delete('{offer}', [OwnFeeOfferController::class, 'destroy'])->middleware(['can:withdraw,offer', 'throttle:api'])->defaults('surface', 'console')->name('fee-offers.destroy');
    });
