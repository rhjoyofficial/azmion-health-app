<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Payments\Http\Controllers\Api\DoctorEarningsController;
use App\Modules\Payments\Http\Controllers\Console\EarningsController;
use App\Modules\Payments\Http\Controllers\Console\PayoutAccountController;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

// WP-13c, the doctor (plan-WP-13, "Routes"). No address names a doctor: the row is found from who is signed in.
Route::prefix('console/earnings')->name('console.earnings.')->whereUuid(['withdrawal', 'item'])
    ->middleware(['web', 'auth', 'device-session', 'surface:console', 'idle', 'auth-page'])->group(function (): void {
        $ask = 'can:payments.withdrawals.request';
        $account = 'can:payments.payout_account.change_own';

        Route::get('/', [EarningsController::class, 'index'])->middleware([$ask, 'throttle:api'])->defaults('surface', 'console')->name('index');
        Route::post('withdrawals', [EarningsController::class, 'store'])->middleware([$ask, 'step_up', 'throttle:api'])->defaults('surface', 'console')->name('withdrawals.store');
        Route::post('withdrawals/{withdrawal}/cancel', [EarningsController::class, 'cancel'])->middleware([$ask, 'step_up', 'throttle:api'])->defaults('surface', 'console')->name('withdrawals.cancel');
        Route::get('statements/{item}', [EarningsController::class, 'statement'])->middleware(['signed', $ask, 'throttle:api'])->defaults('surface', 'console')->name('statements.show');
        Route::get('account', [PayoutAccountController::class, 'show'])->middleware([$account, 'throttle:api'])->defaults('surface', 'console')->name('account');
        Route::put('account', [PayoutAccountController::class, 'update'])->middleware([$account, 'step_up', 'throttle:api'])->defaults('surface', 'console')->name('account.save');
    });

// The doctor app (spec/05, M08).
Route::prefix('api/v1/doctor/me')->name('api.doctor.')
    ->middleware(['api', 'auth:sanctum', 'token-fresh', CheckAbilities::class.':app:doctor', 'consent-current', 'auth-page', 'can:payments.withdrawals.request'])->group(function (): void {
        Route::get('earnings', [DoctorEarningsController::class, 'show'])->middleware('throttle:api')->name('earnings');
        Route::get('withdrawals', [DoctorEarningsController::class, 'index'])->middleware('throttle:api')->name('withdrawals');
        Route::post('withdrawals', [DoctorEarningsController::class, 'store'])->middleware(['step_up', 'throttle:api', Idempotency::class])->name('withdrawals.ask');
    });
