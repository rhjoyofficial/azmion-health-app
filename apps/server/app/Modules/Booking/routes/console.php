<?php

declare(strict_types=1);

use App\Modules\Booking\Http\Controllers\Console\ConsultBookingController;
use App\Modules\Booking\Support\BookingPermissions;
use Illuminate\Support\Facades\Route;

// WP-12a group D, the doctor: the own bookings. BookingPolicy::readAsDoctor() is asked for each one, also behind a signed link.
Route::prefix('console')->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page', 'can:'.BookingPermissions::INTAKE_READ, 'throttle:api'])
    ->name('console.bookings.')->whereUuid(['booking', 'file'])->group(function (): void {
        Route::get('bookings', [ConsultBookingController::class, 'index'])->name('index');
        Route::get('bookings/voice-notes/{file}', [ConsultBookingController::class, 'voiceNote'])->middleware('signed')->name('voice-notes.show');
        Route::get('bookings/{booking}', [ConsultBookingController::class, 'show'])->name('show');
    });
