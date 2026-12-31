<?php

declare(strict_types=1);

use App\Modules\Payments\Http\Controllers\Patient\ChatPayController;
use App\Modules\Payments\Http\Controllers\Patient\OrderPayController;
use App\Modules\Payments\Http\Controllers\Patient\PapersController;
use App\Modules\Payments\Http\Controllers\Patient\PayController;
use App\Modules\Payments\Http\Controllers\Patient\PaymentsController;
use App\Modules\Payments\Http\Controllers\Patient\PayPageController;
use App\Modules\Payments\Http\Controllers\Patient\RefundsController;
use App\Modules\Payments\Http\Controllers\Patient\WaitController;
use Illuminate\Support\Facades\Route;

// WP-13a, the patient (plan-WP-13, "Routes"). An address with a person asks both scopes of a caregiver; one with a checkout or a payment
// names no person: its controller or Action asks, and a stranger's id is a 404.
Route::prefix('app')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page'])
    ->name('app.')->whereUuid(['person', 'booking', 'order', 'chat', 'checkout', 'payment', 'invoice', 'refund'])->group(function (): void {
        $pay = 'can:payments.checkout.pay';
        $read = 'can:payments.payments.read_own';
        $ask = 'can:payments.refunds.request';

        Route::prefix('people/{person}/bookings/{booking}')->name('people.bookings.')->group(function () use ($pay): void {
            // A caregiver needs both scopes: `person:a,b` would be one of them.
            Route::get('pay', [PayPageController::class, 'show'])->middleware([$pay, 'throttle:api', 'person:bookings', 'person:payments'])->name('pay.show');
            Route::post('pay/quote', [PayPageController::class, 'price'])->middleware([$pay, 'can:perks.rewards.use', 'throttle:api', 'person:bookings', 'person:payments'])->name('pay.quote');
            Route::post('pay', [PayController::class, 'store'])->middleware([$pay, 'throttle:booking_write', 'person:bookings', 'person:payments'])->name('pay');
        });
        // An order at a partner (WP-22): the same page and the same two scopes.
        Route::prefix('people/{person}/orders/{order}')->name('people.orders.')->group(function () use ($pay): void {
            Route::get('pay', [OrderPayController::class, 'show'])->middleware([$pay, 'throttle:api', 'person:bookings', 'person:payments'])->name('pay.show');
            Route::post('pay', [OrderPayController::class, 'store'])->middleware([$pay, 'throttle:booking_write', 'person:bookings', 'person:payments'])->name('pay');
        });
        // A talk for a doctor on duty (WP-21): it may cost less with a code or tokens, as a consult may.
        Route::prefix('people/{person}/doctor-chats/{chat}')->name('people.doctor-chats.')->group(function () use ($pay): void {
            Route::get('pay', [ChatPayController::class, 'show'])->middleware([$pay, 'throttle:api', 'person:act_for', 'person:payments'])->name('pay.show');
            Route::post('pay/quote', [ChatPayController::class, 'price'])->middleware([$pay, 'can:perks.rewards.use', 'throttle:api', 'person:act_for', 'person:payments'])->name('pay.quote');
            Route::post('pay', [ChatPayController::class, 'store'])->middleware([$pay, 'throttle:booking_write', 'person:act_for', 'person:payments'])->name('pay');
        });
        Route::prefix('payments')->name('payments.')->group(function () use ($pay, $read, $ask): void {
            Route::get('/', [PaymentsController::class, 'index'])->middleware([$read, 'throttle:api'])->name('index');
            Route::get('papers/{invoice}', [PapersController::class, 'show'])->middleware(['signed', $read, 'throttle:api'])->name('papers.show');
            Route::get('{checkout}', [PaymentsController::class, 'show'])->middleware([$read, 'throttle:api'])->name('show');
            // Never `booking_write`: whoever has used up that hour can still stop.
            Route::post('{checkout}/stop', [PayController::class, 'stop'])->middleware([$pay, 'throttle:api'])->name('stop');
            Route::post('{checkout}/refund-request', [RefundsController::class, 'ask'])->middleware([$ask, 'throttle:booking_write'])->name('refund-request');
            Route::get('{payment}/wait', [WaitController::class, 'show'])->middleware([$pay, 'throttle:api'])->name('wait');
            Route::get('{payment}/state', [WaitController::class, 'state'])->middleware([$pay, 'throttle:api'])->name('state');
        });
        Route::post('refunds/{refund}/to-wallet', [RefundsController::class, 'toWallet'])->middleware([$ask, 'throttle:api'])->name('refunds.to-wallet');
    });
