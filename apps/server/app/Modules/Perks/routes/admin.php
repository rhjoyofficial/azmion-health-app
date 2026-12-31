<?php

declare(strict_types=1);

use App\Modules\Perks\Http\Controllers\Admin\CouponsController;
use App\Modules\Perks\Http\Controllers\Admin\StepsController;
use App\Modules\Perks\Support\OfficeRights;
use Illuminate\Support\Facades\Route;

// WP-14a: what we give away. Finance looks, an admin changes, and every change asks for a fresh proof of who is there (`step_up`).
Route::prefix('admin/perks')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page', 'can:'.OfficeRights::LOOK])
    ->name('admin.perks.')->whereUuid(['coupon', 'step'])->whereIn('kind', ['loyalty', 'shop'])->group(function (): void {
        Route::middleware('throttle:api')->group(function (): void {
            Route::get('coupons', [CouponsController::class, 'index'])->name('coupons.index');
            Route::get('steps', [StepsController::class, 'index'])->name('steps.index');
        });
        Route::middleware(['can:'.OfficeRights::CHANGE[1], 'step_up', 'throttle:api'])->group(function (): void {
            Route::post('coupons', [CouponsController::class, 'store'])->defaults('surface', 'admin')->name('coupons.store');
            foreach (['on', 'off', 'uses', 'end'] as $way) {
                Route::post("coupons/{coupon}/{$way}", [CouponsController::class, $way])->defaults('surface', 'admin')->name("coupons.{$way}");
            }
            Route::post('steps/{kind}', [StepsController::class, 'store'])->defaults('surface', 'admin')->name('steps.store');
            foreach (['on', 'off', 'terms', 'names'] as $way) {
                Route::post("steps/{kind}/{step}/{$way}", [StepsController::class, $way])->defaults('surface', 'admin')->name("steps.{$way}");
            }
        });
    });
