<?php

declare(strict_types=1);

use App\Modules\Booking\Http\Controllers\Admin\DoctorOutController;
use App\Modules\Booking\Http\Controllers\Admin\NoShowController;
use App\Modules\Booking\Http\Controllers\Admin\OfficeBookingController;
use App\Modules\Booking\Http\Controllers\FormWithReasonController;
use App\Modules\Booking\Http\Middleware\LimitOfficeSearch;
use App\Modules\Booking\Support\BookingPermissions;
use Illuminate\Support\Facades\Route;

// WP-12a group D, the office (AD-15, decisions 31 and 46): no form, no voice note, no ticked sign on any of these pages. A write
// needs both keys: patients hold the one for their own bookings, and finance reads the list but cancels nothing.
Route::prefix('admin')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page', 'can:'.BookingPermissions::READ_OFFICE, 'throttle:api'])
    ->name('admin.bookings.')->whereUuid('booking')->group(function (): void {
        Route::get('bookings', [OfficeBookingController::class, 'index'])->middleware(LimitOfficeSearch::class)->name('index');
        Route::get('bookings/{booking}', [OfficeBookingController::class, 'show'])->name('show');
        // WP-19b: for a doctor on the phone. BookingPolicy::actForDoctor() is asked for each one, and never a booking of the own side.
        Route::get('bookings/{booking}/pass-doctors', [DoctorOutController::class, 'show'])->middleware('can:'.BookingPermissions::DOCTOR_OUT)->name('doctor-out');
        Route::post('bookings/{booking}/cannot-come', [DoctorOutController::class, 'store'])
            ->middleware(['can:'.BookingPermissions::DOCTOR_OUT, 'throttle:booking_write'])->name('doctor-out.store');
        Route::post('bookings/{booking}/cancel', [OfficeBookingController::class, 'cancel'])->middleware('can:'.BookingPermissions::CHANGE)->name('cancel');
        Route::post('bookings/{booking}/called', [OfficeBookingController::class, 'called'])->middleware('can:'.BookingPermissions::CHANGE)->name('called');
        // WP-12b group H (decision 42): a person overrules a no-show.
        Route::post('bookings/{booking}/no-show', NoShowController::class)->middleware('can:'.BookingPermissions::NO_SHOW_OVERRIDE)->name('no-show');
    });

// The medical lead reads the form of any booking with a written reason (plan-WP-19 decision 20). They have no list of bookings.
Route::prefix('admin')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page', 'can:'.BookingPermissions::INTAKE_READ, 'throttle:api'])
    ->name('admin.booking-forms.')->whereUuid(['booking', 'file'])->controller(FormWithReasonController::class)->group(function (): void {
        Route::post('bookings/{booking}/form', 'show')->name('show');
        Route::get('booking-forms/voice-notes/{file}', 'voiceNote')->middleware('signed')->name('voice-note');
    });
