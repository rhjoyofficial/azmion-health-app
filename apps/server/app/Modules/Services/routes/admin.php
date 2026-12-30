<?php

declare(strict_types=1);

use App\Modules\Services\Http\Controllers\Admin\PartnerOrderController;
use App\Modules\Services\Support\ServicePermissions;
use Illuminate\Support\Facades\Route;

// WP-22a, the page of a partner (AD-62, AD-63). The right says that a role may do this at all; PartnerSide says with which orders.
Route::prefix('admin/partner/orders')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page', 'can:'.ServicePermissions::PARTNER_ORDERS])
    ->name('admin.partner.orders.')->whereUuid('order')->group(function (): void {
        Route::get('/', [PartnerOrderController::class, 'index'])->middleware('throttle:api')->name('index');
        Route::get('{order}', [PartnerOrderController::class, 'show'])->middleware('throttle:api')->name('show');
        foreach (['accept', 'decline', 'visitor', 'sample', 'complete'] as $step) {
            Route::post("{order}/{$step}", [PartnerOrderController::class, $step])->middleware('throttle:partner_actions')->name($step);
        }
    });
