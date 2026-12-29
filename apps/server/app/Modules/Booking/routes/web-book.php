<?php

declare(strict_types=1);

use App\Modules\Booking\Http\Controllers\Web\BookController;
use App\Modules\Booking\Http\Controllers\Web\BookingMenuController;
use App\Modules\Booking\Http\Controllers\Web\BookingStoreController;
use App\Modules\Booking\Http\Controllers\Web\DangerCheckController;
use App\Modules\Booking\Support\BookingPermissions;
use Illuminate\Support\Facades\Route;

// WP-12a group A: from "is my area covered" to a held time (plan-WP-12, route table). `person:bookings` is the only binding of
// {person}: a stranger's id is a 404. The danger check has a limiter of its own (decision 11).
Route::prefix('app')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page'])
    ->name('app.')->whereUuid(['person', 'doctor', 'check'])->group(function (): void {
        $search = 'can:'.BookingPermissions::SEARCH;
        $check = 'can:'.BookingPermissions::DANGER_CHECK;
        $book = 'can:'.BookingPermissions::BOOK;

        // The menu names no person: both send on to the one who was picked, or to the own person.
        Route::get('book', [BookingMenuController::class, 'book'])->middleware([$book, 'throttle:api'])->name('book');
        Route::get('bookings', [BookingMenuController::class, 'bookings'])->middleware(['can:'.BookingPermissions::CHANGE, 'throttle:api'])->name('bookings');

        // The button on the public page of a doctor. It names no person, so it sends on to the one who was picked last.
        Route::get('book/{doctor}', [BookController::class, 'doctor'])->middleware([$search, 'throttle:api'])->name('book.doctor');

        Route::prefix('people/{person}')->name('people.')->group(function () use ($search, $check, $book): void {
            Route::get('book', [BookController::class, 'start'])->middleware([$book, 'throttle:api', 'person:bookings'])->name('book');
            Route::get('book/doctors', [BookController::class, 'doctors'])->middleware([$search, 'throttle:api', 'person:bookings'])->name('book.doctors');
            Route::get('book/doctors/{doctor}', [BookController::class, 'times'])->middleware([$search, 'throttle:api', 'person:bookings'])->name('book.times');
            Route::get('emergency', [DangerCheckController::class, 'emergency'])->middleware([$check, 'throttle:api', 'person:bookings'])->name('emergency');
            Route::post('danger-checks', [DangerCheckController::class, 'store'])->middleware([$check, 'throttle:danger_check', 'person:bookings'])->name('danger-checks.store');
            Route::post('danger-checks/{check}/left', [DangerCheckController::class, 'left'])->middleware([$check, 'throttle:api', 'person:bookings'])->name('danger-checks.left');
            Route::post('bookings', BookingStoreController::class)->middleware([$book, 'throttle:booking_write', 'person:bookings'])->name('bookings.store');
        });
    });
