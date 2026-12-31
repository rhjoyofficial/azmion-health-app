<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Booking\Http\Controllers\Console\ConsultBookingController;
use App\Modules\Booking\Http\Controllers\Console\ConsultReferralController;
use App\Modules\Booking\Http\Controllers\Console\DoctorOutController;
use App\Modules\Booking\Support\BookingPermissions;
use Illuminate\Support\Facades\Route;

// WP-12a group D, the doctor: the own bookings. BookingPolicy::readAsDoctor() is asked for each one, also behind a signed link.
Route::prefix('console')->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page', 'can:'.BookingPermissions::INTAKE_READ, 'throttle:api'])
    ->name('console.bookings.')->whereUuid(['booking', 'file'])->group(function (): void {
        Route::get('bookings', [ConsultBookingController::class, 'index'])->name('index');
        Route::get('bookings/voice-notes/{file}', [ConsultBookingController::class, 'voiceNote'])->middleware('signed')->name('voice-notes.show');
        // WP-19b: also the supervisor of a running shift, for a booking of somebody else. BookingPolicy::actForDoctor() is asked for each one.
        Route::get('bookings/{booking}/pass-doctors', [DoctorOutController::class, 'show'])->middleware('can:'.BookingPermissions::DOCTOR_OUT)->name('doctor-out');
        Route::post('bookings/{booking}/cannot-come', [DoctorOutController::class, 'store'])
            ->middleware(['can:'.BookingPermissions::DOCTOR_OUT, 'throttle:booking_write'])->name('doctor-out.store');
        Route::get('bookings/{booking}', [ConsultBookingController::class, 'show'])->name('show');
    });

// The form DC-28 of the workspace (plan-WP-19 decision 28). Whose consult it is, and whether its call is over, is asked behind each.
Route::prefix('console/consults/{consult}/referral')->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page', 'can:'.BookingPermissions::REFERRAL_CREATE])
    ->name('console.consults.referral.')->whereUuid('consult')->group(function (): void {
        Route::get('/', [ConsultReferralController::class, 'index'])->middleware('throttle:api')->name('index');
        Route::post('/', [ConsultReferralController::class, 'store'])->middleware(['throttle:booking_write', Idempotency::class])->name('store');
    });
