<?php

declare(strict_types=1);

use App\Modules\Booking\Http\Controllers\Admin\BesideBookingController;
use App\Modules\Booking\Http\Controllers\Admin\BookBesideController;
use App\Modules\Booking\Http\Controllers\Admin\HelpController;
use App\Modules\Booking\Http\Controllers\Admin\RegisterController;
use App\Modules\Booking\Http\Middleware\InOpenSession;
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
        // Inside a session (decisions 23 to 27): InOpenSession proves the open session first, and all of it belongs to the login of
        // the patient. Paying is in the Payments module (routes/hw-pay.php), the call in the Calls module (routes/hw-call.php).
        Route::prefix('sessions/{session}')->middleware(InOpenSession::class)->name('sessions.')->whereUuid(['doctor', 'check', 'booking'])->group(function (): void {
            Route::get('/', [BookBesideController::class, 'home'])->middleware('throttle:api')->defaults('surface', 'admin')->name('show');
            Route::get('book', [BookBesideController::class, 'start'])->middleware(['can:'.BookingPermissions::BOOK, 'throttle:api'])->defaults('surface', 'admin')->name('book');
            Route::get('book/doctors', [BookBesideController::class, 'doctors'])->middleware(['can:'.BookingPermissions::SEARCH, 'throttle:api'])->defaults('surface', 'admin')->name('book.doctors');
            Route::get('book/doctors/{doctor}', [BookBesideController::class, 'times'])->middleware(['can:'.BookingPermissions::SEARCH, 'throttle:api'])->defaults('surface', 'admin')->name('book.times');
            Route::get('emergency', [BookBesideController::class, 'emergency'])->middleware(['can:'.BookingPermissions::DANGER_CHECK, 'throttle:api'])->defaults('surface', 'admin')->name('emergency');
            Route::post('danger-checks', [BookBesideController::class, 'check'])->middleware(['can:'.BookingPermissions::DANGER_CHECK, 'throttle:danger_check'])->defaults('surface', 'admin')->name('danger-checks.store');
            Route::post('danger-checks/{check}/left', [BookBesideController::class, 'left'])->middleware(['can:'.BookingPermissions::DANGER_CHECK, 'throttle:api'])->defaults('surface', 'admin')->name('danger-checks.left');
            Route::post('bookings', [BookBesideController::class, 'store'])->middleware(['can:'.BookingPermissions::BOOK, 'throttle:booking_write'])->defaults('surface', 'admin')->name('bookings.store');
            Route::get('bookings/{booking}', [BesideBookingController::class, 'show'])->middleware(['can:'.BookingPermissions::BOOK, 'throttle:api'])->defaults('surface', 'admin')->name('bookings.show');
            Route::put('bookings/{booking}/intake', [BesideBookingController::class, 'intake'])->middleware(['can:'.BookingPermissions::INTAKE_FILL, 'throttle:api'])->defaults('surface', 'admin')->name('bookings.intake');
            Route::post('bookings/{booking}/consent/code', [BesideBookingController::class, 'sendCode'])->middleware(['can:'.BookingPermissions::CONSENT, 'throttle:otp_send'])->defaults('surface', 'admin')->name('bookings.consent.code');
            Route::post('bookings/{booking}/consent', [BesideBookingController::class, 'consent'])->middleware(['can:'.BookingPermissions::CONSENT, 'throttle:otp_verify'])->defaults('surface', 'admin')->name('bookings.consent');
        });
    });
