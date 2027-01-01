<?php

declare(strict_types=1);

use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Payments\Http\Controllers\Practice\PracticeBankController;
use Illuminate\Support\Facades\Route;

// The bank page of our own. This file is read only where APP_ENV is local or testing; the controller asks again, sample mode included.
Route::middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page', 'can:payments.checkout.pay', 'throttle:api'])
    ->name('app.practice-bank.')->whereUuid('payment')->group(function (): void {
        Route::get('practice-bank/{payment}', [PracticeBankController::class, 'show'])->name('show');
        Route::post('practice-bank/{payment}', [PracticeBankController::class, 'press'])->name('press');
    });
// The same page for a health worker beside the patient (plan-WP-24 decision 26); PayBesideController sends them here.
Route::prefix('hw')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page', 'can:'.BookingPermissions::HELP_LOOK_UP, 'can:payments.checkout.pay', 'throttle:api'])
    ->name('hw.practice-bank.')->whereUuid('payment')->group(function (): void {
        Route::get('practice-bank/{payment}', [PracticeBankController::class, 'show'])->defaults('surface', 'admin')->name('show');
        Route::post('practice-bank/{payment}', [PracticeBankController::class, 'press'])->defaults('surface', 'admin')->name('press');
    });
