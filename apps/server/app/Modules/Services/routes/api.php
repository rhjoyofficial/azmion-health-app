<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Services\Http\Controllers\Api\LabOrdersController;
use App\Modules\Services\Support\ServicePermissions;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

// WP-22a below `api/v1`, the names of spec/05 M13. The rights on the person are asked in the Actions: here nothing names one.
Route::middleware(['auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient', 'consent-current', 'auth-page'])
    ->name('api.')->whereUuid(['order'])->group(function (): void {
        $place = 'can:'.ServicePermissions::PLACE;
        Route::post('lab-orders', [LabOrdersController::class, 'store'])->middleware([$place, 'throttle:service_orders', Idempotency::class])->name('lab-orders.store');
        Route::get('lab-orders', [LabOrdersController::class, 'index'])->middleware([$place, 'throttle:api'])->name('lab-orders.index');
        Route::get('lab-orders/{order}', [LabOrdersController::class, 'show'])->middleware([$place, 'throttle:api'])->name('lab-orders.show');
        Route::post('orders/lab/{order}/cancel', [LabOrdersController::class, 'cancel'])->middleware([$place, 'throttle:api', Idempotency::class])->name('lab-orders.cancel');
    });
