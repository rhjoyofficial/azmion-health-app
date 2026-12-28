<?php

declare(strict_types=1);

use App\Modules\Payments\Http\Controllers\Admin\ApprovalsController;
use App\Modules\Payments\Http\Controllers\Admin\MoneyHomeController;
use App\Modules\Payments\Http\Controllers\Admin\PapersController;
use App\Modules\Payments\Http\Controllers\Admin\PaymentsController;
use App\Modules\Payments\Http\Controllers\Admin\RefundRequestsController;
use App\Modules\Payments\Http\Controllers\Admin\RefundsController;
use App\Modules\Payments\Support\MoneyRights;
use Illuminate\Support\Facades\Route;

// WP-13a, finance (plan-WP-13, "Routes"). Every write that moves money asks for a fresh proof of who is there (`step_up`).
Route::prefix('admin/money')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page'])
    ->name('admin.money.')->whereUuid(['payment', 'refund', 'checkout', 'request', 'invoice', 'approval'])->group(function (): void {
        $read = 'can:payments.ledger.read';
        $issue = 'can:payments.refunds.issue';
        $held = ['can:payments.held_payments.decide', 'step_up', 'throttle:api'];

        Route::get('/', [MoneyHomeController::class, 'index'])->middleware([$read, 'throttle:api'])->name('home');
        Route::get('payments', [PaymentsController::class, 'index'])->middleware([$read, 'throttle:api'])->name('payments.index');
        Route::get('payments/{payment}', [PaymentsController::class, 'show'])->middleware([$read, 'throttle:api'])->name('payments.show');
        Route::post('payments/{payment}/release', [PaymentsController::class, 'release'])->middleware($held)->defaults('surface', 'admin')->name('payments.release');
        Route::post('payments/{payment}/refuse', [PaymentsController::class, 'refuse'])->middleware($held)->defaults('surface', 'admin')->name('payments.refuse');

        Route::get('refunds', [RefundsController::class, 'index'])->middleware([$issue, 'throttle:api'])->name('refunds.index');
        Route::middleware([$issue, 'step_up', 'throttle:api'])->group(function (): void {
            Route::post('refunds', [RefundsController::class, 'store'])->defaults('surface', 'admin')->name('refunds.store');
            foreach (['approve' => 'approve', 'refuse' => 'refuse', 'again' => 'again', 'to-wallet' => 'toWallet', 'panel' => 'panel'] as $path => $method) {
                Route::post("refunds/{refund}/{$path}", [RefundsController::class, $method])->defaults('surface', 'admin')->name("refunds.{$path}");
            }
            Route::post('refund-requests/{request}/answer', [RefundRequestsController::class, 'answer'])->defaults('surface', 'admin')->name('refund-requests.answer');
        });
        // Support writes down what a patient asks for; no money moves by it.
        Route::post('checkouts/{checkout}/refund-request', [RefundRequestsController::class, 'store'])->middleware(['can:payments.refunds.request', 'throttle:api'])->name('checkouts.refund-request');

        Route::get('papers', [PapersController::class, 'index'])->middleware([$read, 'throttle:api'])->name('papers.index');
        Route::get('papers/{invoice}', [PapersController::class, 'show'])->middleware(['signed', $read, 'throttle:api'])->name('papers.show');

        // Each kind of request has its own right: the route asks for one of them, TwoPeople for the one of the row.
        Route::middleware(['can_any:'.implode(',', array_values(array_unique(MoneyRights::OF_KIND))), 'step_up', 'throttle:api'])->group(function (): void {
            Route::post('approvals/{approval}/approve', [ApprovalsController::class, 'approve'])->defaults('surface', 'admin')->name('approvals.approve');
            Route::post('approvals/{approval}/refuse', [ApprovalsController::class, 'refuse'])->defaults('surface', 'admin')->name('approvals.refuse');
        });
    });
