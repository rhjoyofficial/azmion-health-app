<?php

declare(strict_types=1);

use App\Modules\Booking\Http\Middleware\InOpenSession;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Payments\Http\Controllers\Admin\PayBesideController;
use Illuminate\Support\Facades\Route;

// Paying beside a health worker (plan-WP-24 decision 26): over the page of the bank alone, inside an open session.
Route::prefix('hw/sessions/{session}')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page', 'can:'.BookingPermissions::HELP_LOOK_UP, 'can:payments.checkout.pay', InOpenSession::class])
    ->name('hw.sessions.')->whereUuid(['session', 'booking', 'payment'])->group(function (): void {
        Route::post('bookings/{booking}/pay', [PayBesideController::class, 'store'])->middleware('throttle:booking_write')->defaults('surface', 'admin')->name('bookings.pay');
        Route::get('payments/{payment}/wait', [PayBesideController::class, 'wait'])->middleware('throttle:api')->defaults('surface', 'admin')->name('payments.wait');
        Route::get('payments/{payment}/state', [PayBesideController::class, 'state'])->middleware('throttle:api')->defaults('surface', 'admin')->name('payments.state');
    });

// Back from the bank, for whoever holds the phone: it only sends on, and each page behind it asks for itself.
Route::get('payments/{payment}/back', [PayBesideController::class, 'back'])->middleware(['auth', 'device-session', 'consent-current', 'auth-page', 'can:payments.checkout.pay', 'throttle:api'])->whereUuid('payment')->name('payments.back');
