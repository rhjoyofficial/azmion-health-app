<?php

declare(strict_types=1);

use App\Modules\Services\Http\Controllers\Admin\OfficeOrderController;
use App\Modules\Services\Http\Controllers\Admin\PartnerController;
use App\Modules\Services\Http\Controllers\Admin\PartnerOrderController;
use App\Modules\Services\Support\ServicePermissions;
use Illuminate\Support\Facades\Route;

// WP-22a, the page of a partner (AD-62, AD-63). The right says that a role may do this at all; PartnerSide says with which orders.
Route::prefix('admin/partner/orders')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page', 'can:'.ServicePermissions::PARTNER_ORDERS])
    ->name('admin.partner.orders.')->whereUuid('order')->group(function (): void {
        Route::get('/', [PartnerOrderController::class, 'index'])->middleware('throttle:api')->name('index');
        Route::get('{order}', [PartnerOrderController::class, 'show'])->middleware('throttle:api')->name('show');
        foreach (['accept', 'decline', 'visitor', 'sample', 'offer', 'packed', 'complete'] as $step) {
            Route::post("{order}/{$step}", [PartnerOrderController::class, $step])->middleware('throttle:partner_actions')->name($step);
        }
        Route::post('{order}/on-the-way', [PartnerOrderController::class, 'onTheWay'])->middleware('throttle:partner_actions')->name('on-the-way');
    });

// WP-22a, the partners in the hands of the office (AD-47, AD-48). The PIN is asked again for a login, for the end and for our share.
Route::prefix('admin/partners')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page', 'can:'.ServicePermissions::PARTNERS, 'throttle:api'])
    ->name('admin.partners.')->whereUuid(['partner', 'line', 'login'])->group(function (): void {
        Route::get('/', [PartnerController::class, 'index'])->name('index');
        Route::post('/', [PartnerController::class, 'store'])->name('store');
        Route::get('{partner}', [PartnerController::class, 'show'])->name('show');
        Route::put('{partner}', [PartnerController::class, 'update'])->name('update');
        Route::post('{partner}/pause', [PartnerController::class, 'pause'])->name('pause');
        Route::post('{partner}/resume', [PartnerController::class, 'resume'])->name('resume');
        Route::post('{partner}/prices', [PartnerController::class, 'addPrice'])->name('prices.store');
        Route::put('{partner}/prices/{line}', [PartnerController::class, 'changePrice'])->name('prices.update');
        Route::middleware('step_up')->group(function (): void {
            Route::post('{partner}/end', [PartnerController::class, 'end'])->defaults('surface', 'admin')->name('end');
            Route::post('{partner}/logins', [PartnerController::class, 'addLogin'])->defaults('surface', 'admin')->name('logins.store');
            Route::post('{partner}/logins/{login}/remove', [PartnerController::class, 'removeLogin'])->defaults('surface', 'admin')->name('logins.remove');
            Route::post('{partner}/share', [PartnerController::class, 'share'])->defaults('surface', 'admin')->name('share');
        });
    });

// WP-22b, all orders for the office (AD-49). Finance may look at the money; whatever touches an order or a patient needs the partners' right too.
Route::prefix('admin/service-orders')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page', 'can:'.ServicePermissions::TRACK, 'throttle:api'])
    ->name('admin.service-orders.')->whereUuid(['order', 'item'])->group(function (): void {
        Route::get('/', [OfficeOrderController::class, 'index'])->name('index');
        Route::get('owed', [OfficeOrderController::class, 'owed'])->name('owed');
        Route::get('{order}', [OfficeOrderController::class, 'show'])->name('show');
        Route::middleware('can:'.ServicePermissions::PARTNERS)->group(function (): void {
            Route::post('{order}/phone', [OfficeOrderController::class, 'phone'])->name('phone');
            Route::post('{order}/handled', [OfficeOrderController::class, 'handled'])->name('handled');
            Route::post('{order}/stop', [OfficeOrderController::class, 'stop'])->middleware('step_up')->defaults('surface', 'admin')->name('stop');
            Route::post('{order}/report/{item}/withdraw', [OfficeOrderController::class, 'withdraw'])->middleware('step_up')->defaults('surface', 'admin')->name('report.withdraw');
        });
    });
