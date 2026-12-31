<?php

declare(strict_types=1);

use App\Modules\Booking\Http\Controllers\Admin\HelpController;
use App\Modules\Booking\Http\Controllers\Admin\RegisterController;
use App\Modules\Booking\Support\BookingPermissions;
use Illuminate\Support\Facades\Route;

// WP-24c, the health worker beside a patient (plan-WP-24 decisions 20 to 22): on the surface of our people, phone width first. The number is
// posted and kept in the session of the login; it stands in no address.
Route::prefix('hw')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page', 'can:'.BookingPermissions::HELP_LOOK_UP])
    ->name('hw.')->whereUuid('session')->group(function (): void {
        Route::get('/', [HelpController::class, 'index'])->middleware('throttle:api')->defaults('surface', 'admin')->name('index');
        Route::post('lookup', [HelpController::class, 'lookUp'])->middleware('throttle:hw_lookup')->defaults('surface', 'admin')->name('lookup');
        Route::post('start-over', [HelpController::class, 'startOver'])->middleware('throttle:api')->defaults('surface', 'admin')->name('start-over');
        Route::post('sessions', [HelpController::class, 'sendCode'])->middleware('throttle:otp_send')->defaults('surface', 'admin')->name('sessions.code');
        Route::post('sessions/verify', [HelpController::class, 'checkCode'])->middleware('throttle:otp_verify')->defaults('surface', 'admin')->name('sessions.verify');
        Route::post('sessions/person', [HelpController::class, 'pick'])->middleware('throttle:booking_write')->defaults('surface', 'admin')->name('sessions.person');
        // Decision 27: the patient beside them has no account yet, or belongs to the family of whoever holds the number.
        Route::prefix('patients')->middleware('can:'.BookingPermissions::HELP_REGISTER)->name('patients.')->group(function (): void {
            Route::post('/', [RegisterController::class, 'store'])->middleware('throttle:otp_send')->defaults('surface', 'admin')->name('store');
            Route::post('code', [RegisterController::class, 'sendCode'])->middleware('throttle:otp_send')->defaults('surface', 'admin')->name('code');
            Route::post('verify', [RegisterController::class, 'verify'])->middleware('throttle:otp_verify')->defaults('surface', 'admin')->name('verify');
            Route::post('family', [RegisterController::class, 'family'])->middleware('throttle:booking_write')->defaults('surface', 'admin')->name('family');
        });
        Route::post('sessions/{session}/end', [HelpController::class, 'end'])->middleware('throttle:api')->defaults('surface', 'admin')->name('sessions.end');
    });
