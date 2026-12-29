<?php

declare(strict_types=1);

use App\Modules\Payments\Http\Controllers\Admin\DuesController as AdminDues;
use App\Modules\Payments\Http\Controllers\Admin\WalletPayoutsController;
use App\Modules\Payments\Http\Controllers\Admin\WalletsController;
use App\Modules\Payments\Http\Controllers\Patient\DuesController;
use App\Modules\Payments\Http\Controllers\Patient\WalletController;
use Illuminate\Support\Facades\Route;

// WP-13b, the patient (plan-WP-13, "Routes"). Money that leaves the wallet asks for the PIN again.
Route::prefix('app')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page'])
    ->name('app.')->whereUuid(['person', 'due', 'payout'])->group(function (): void {
        $read = 'can:payments.payments.read_own';
        $ask = 'can:payments.refunds.request';
        $dues = 'can:payments.dues.pay_own';

        Route::get('wallet', [WalletController::class, 'show'])->middleware([$read, 'throttle:api'])->name('wallet.show');
        Route::post('wallet/payouts', [WalletController::class, 'ask'])->middleware([$ask, 'step_up', 'throttle:booking_write'])->defaults('surface', 'app')->name('wallet.payouts.store');
        // Without the PIN and never `booking_write`: whoever finds a request that was not theirs stops it at once.
        Route::post('wallet/payouts/{payout}/stop', [WalletController::class, 'stop'])->middleware([$read, 'throttle:api'])->name('wallet.payouts.stop');

        Route::get('people/{person}/dues', [DuesController::class, 'index'])->middleware([$dues, 'throttle:api', 'person:payments'])->name('people.dues.index');
        Route::get('dues/{due}/pay', [DuesController::class, 'pay'])->middleware([$dues, 'throttle:api'])->name('dues.pay.show');
        Route::post('dues/{due}/pay', [DuesController::class, 'store'])->middleware([$dues, 'throttle:booking_write'])->name('dues.pay');
    });

// Finance.
Route::prefix('admin/money')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page'])
    ->name('admin.money.')->whereUuid(['due', 'user', 'payout'])->group(function (): void {
        $adjust = 'can:payments.balances.adjust';
        $issue = 'can:payments.refunds.issue';

        Route::get('dues', [AdminDues::class, 'index'])->middleware(['can:payments.dues.read', 'throttle:api'])->name('dues.index');
        Route::post('dues/{due}/waive', [AdminDues::class, 'waive'])->middleware(['can:payments.dues.waive', 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('dues.waive');
        Route::post('wallets/{user}/adjust', [WalletsController::class, 'adjust'])->middleware([$adjust, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('wallets.adjust');

        Route::get('wallet-payouts', [WalletPayoutsController::class, 'index'])->middleware([$adjust, 'throttle:api'])->name('wallet-payouts.index');
        foreach (['ask' => 'ask', 'refuse' => 'refuse', 'paid' => 'paid'] as $path => $method) {
            Route::post("wallet-payouts/{payout}/{$path}", [WalletPayoutsController::class, $method])->middleware([$adjust, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name("wallet-payouts.{$path}");
        }
        // The whole account number, one payout at a time: the PIN, the limit for whoever looks up people, and an audit line for each.
        Route::post('wallet-payouts/{payout}/account', [WalletPayoutsController::class, 'account'])->middleware([$adjust, 'step_up', 'throttle:patient_lookup'])->defaults('surface', 'admin')->name('wallet-payouts.account');
        // What the panel of the bank says is asked by the same right as for a refund.
        Route::post('wallet-payouts/{payout}/panel', [WalletPayoutsController::class, 'panel'])->middleware([$issue, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('wallet-payouts.panel');
    });
