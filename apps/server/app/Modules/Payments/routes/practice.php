<?php

declare(strict_types=1);

use App\Modules\Payments\Http\Controllers\Practice\PracticeBankController;
use Illuminate\Support\Facades\Route;

// The bank page of our own. This file is read only where APP_ENV is local or testing; the controller asks again, sample mode included.
Route::middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page', 'can:payments.checkout.pay', 'throttle:api'])
    ->name('app.practice-bank.')->whereUuid('payment')->group(function (): void {
        Route::get('practice-bank/{payment}', [PracticeBankController::class, 'show'])->name('show');
        Route::post('practice-bank/{payment}', [PracticeBankController::class, 'press'])->name('press');
    });
