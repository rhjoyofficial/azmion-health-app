<?php

declare(strict_types=1);

use App\Modules\Booking\Http\Controllers\Web\InstantController;
use App\Modules\Booking\Support\BookingPermissions;
use Illuminate\Support\Facades\Route;

// WP-12b group F, "a doctor now" for the patient (plan-WP-12, route table 12b). The menu and the website name no person, so `app/instant`
// sends on to the one who was picked last. Leaving is never `booking_write`: whoever has used up that hour can still leave.
Route::prefix('app')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page', 'can:'.BookingPermissions::QUEUE_JOIN])
    ->name('app.')->whereUuid(['person', 'booking'])->group(function (): void {
        Route::get('instant', [InstantController::class, 'menu'])->middleware('throttle:api')->name('instant.start');

        Route::prefix('people/{person}')->name('people.')->group(function (): void {
            Route::get('instant', [InstantController::class, 'start'])->middleware(['throttle:api', 'person:bookings'])->name('instant');
            Route::post('instant', [InstantController::class, 'store'])->middleware(['throttle:booking_write', 'person:bookings'])->name('instant.store');
            Route::get('bookings/{booking}/queue', [InstantController::class, 'show'])->middleware(['throttle:api', 'person:bookings'])->name('bookings.queue');
            Route::delete('bookings/{booking}/queue', [InstantController::class, 'leave'])->middleware(['throttle:api', 'person:bookings'])->name('bookings.queue.leave');
        });
    });
