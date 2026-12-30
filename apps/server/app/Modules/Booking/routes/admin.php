<?php

declare(strict_types=1);

use App\Modules\Booking\Http\Controllers\Admin\NoShowController;
use App\Modules\Booking\Http\Controllers\Admin\OfficeBookingController;
use App\Modules\Booking\Http\Middleware\LimitOfficeSearch;
use App\Modules\Booking\Support\BookingPermissions;
use Illuminate\Support\Facades\Route;

// WP-12a group D, the office (AD-15, decisions 31 and 46): no form, no voice note, no ticked sign on any of these pages. A write
// needs both keys: patients hold the one for their own bookings, and finance reads the list but cancels nothing.
Route::prefix('admin')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page', 'can:'.BookingPermissions::READ_OFFICE, 'throttle:api'])
    ->name('admin.bookings.')->whereUuid('booking')->group(function (): void {
        Route::get('bookings', [OfficeBookingController::class, 'index'])->middleware(LimitOfficeSearch::class)->name('index');
        Route::get('bookings/{booking}', [OfficeBookingController::class, 'show'])->name('show');
        Route::post('bookings/{booking}/cancel', [OfficeBookingController::class, 'cancel'])->middleware('can:'.BookingPermissions::CHANGE)->name('cancel');
        Route::post('bookings/{booking}/called', [OfficeBookingController::class, 'called'])->middleware('can:'.BookingPermissions::CHANGE)->name('called');
        // WP-12b group H (decision 42): a person overrules a no-show.
        Route::post('bookings/{booking}/no-show', NoShowController::class)->middleware('can:'.BookingPermissions::NO_SHOW_OVERRIDE)->name('no-show');
    });
