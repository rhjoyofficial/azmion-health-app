<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Payments\Http\Controllers\Api\ChatPayController;
use App\Modules\Payments\Http\Controllers\Api\OrderPayController;
use App\Modules\Payments\Http\Controllers\Api\PapersController;
use App\Modules\Payments\Http\Controllers\Api\PayController;
use App\Modules\Payments\Http\Controllers\Api\PaymentsController;
use App\Modules\Payments\Http\Controllers\Api\RefundsController;
use App\Modules\Payments\Http\Controllers\Api\WalletController;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

// WP-13a below `api/v1`. What was bought is named by its checkout, not by a payment as in spec/05: one that the wallet paid has no payment.
Route::middleware(['auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient', 'consent-current', 'auth-page'])
    ->name('api.')->whereUuid(['booking', 'order', 'chat', 'checkout', 'payment', 'invoice', 'refund', 'due'])->group(function (): void {
        $pay = 'can:payments.checkout.pay';
        $read = 'can:payments.payments.read_own';
        $ask = 'can:payments.refunds.request';

        Route::get('bookings/{booking}/pay', [PaymentsController::class, 'quote'])->middleware([$pay, 'throttle:api'])->name('bookings.pay.show');
        Route::post('bookings/{booking}/pay/quote', [PaymentsController::class, 'price'])->middleware([$pay, 'can:perks.rewards.use', 'throttle:api'])->name('bookings.pay.quote');
        Route::post('bookings/{booking}/pay', [PayController::class, 'store'])->middleware([$pay, 'throttle:booking_write', Idempotency::class])->name('bookings.pay');
        Route::get('service-orders/{order}/pay', [OrderPayController::class, 'show'])->middleware([$pay, 'throttle:api'])->name('service-orders.pay.show');
        Route::post('service-orders/{order}/pay', [OrderPayController::class, 'store'])->middleware([$pay, 'throttle:booking_write', Idempotency::class])->name('service-orders.pay');
        // RT-47: the fee of a talk that goes to a doctor on duty.
        Route::get('doctor-chats/{chat}/checkout', [ChatPayController::class, 'show'])->middleware([$pay, 'throttle:api'])->name('doctor-chats.checkout.show');
        Route::post('doctor-chats/{chat}/checkout', [ChatPayController::class, 'store'])->middleware([$pay, 'throttle:booking_write', Idempotency::class])->name('doctor-chats.checkout');
        Route::get('payments/{payment}', [PaymentsController::class, 'state'])->middleware([$pay, 'throttle:api'])->name('payments.state');
        Route::get('me/payments', [PaymentsController::class, 'index'])->middleware([$read, 'throttle:api'])->name('me.payments.index');
        Route::get('me/payments/{checkout}', [PaymentsController::class, 'show'])->middleware([$read, 'throttle:api'])->name('me.payments.show');
        Route::post('me/payments/{checkout}/stop', [PayController::class, 'stop'])->middleware([$pay, 'throttle:api', Idempotency::class])->name('me.payments.stop');
        Route::post('me/payments/{checkout}/refund-requests', [RefundsController::class, 'ask'])->middleware([$ask, 'throttle:booking_write', Idempotency::class])->name('me.payments.refund-requests');
        Route::get('me/papers/{invoice}', [PapersController::class, 'show'])->middleware([$read, 'throttle:api'])->name('me.papers.show');
        Route::post('me/refunds/{refund}/to-wallet', [RefundsController::class, 'toWallet'])->middleware([$ask, 'throttle:api', Idempotency::class])->name('me.refunds.to-wallet');

        // WP-13b.
        $dues = 'can:payments.dues.pay_own';
        Route::get('me/wallet', [WalletController::class, 'show'])->middleware([$read, 'throttle:api'])->name('me.wallet.show');
        Route::get('me/wallet/entries', [WalletController::class, 'entries'])->middleware([$read, 'throttle:api'])->name('me.wallet.entries');
        Route::get('me/dues', [WalletController::class, 'dues'])->middleware([$dues, 'throttle:api'])->name('me.dues.index');
        Route::post('me/dues/{due}/pay', [WalletController::class, 'pay'])->middleware([$dues, 'throttle:booking_write', Idempotency::class])->name('me.dues.pay');
    });
