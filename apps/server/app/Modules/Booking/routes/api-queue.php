<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Booking\Http\Controllers\Api\InstantQueueController;
use App\Modules\Booking\Support\BookingPermissions;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

// WP-12b below `api/v1` (spec/05 M04): "a doctor now" for the app, with the Actions and limiters of the website. The place in the line
// comes with the payment, so the address names the booking and not the place: the app has it before anything is paid.
Route::prefix('instant-queue/entries')->middleware(['auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient', 'consent-current', 'auth-page', 'can:'.BookingPermissions::QUEUE_JOIN])
    ->name('api.instant-queue.')->whereUuid('booking')->group(function (): void {
        Route::post('/', [InstantQueueController::class, 'store'])->middleware(['throttle:booking_write', Idempotency::class])->name('store');
        Route::get('{booking}', [InstantQueueController::class, 'show'])->middleware('throttle:api')->name('show');
        Route::delete('{booking}', [InstantQueueController::class, 'destroy'])->middleware('throttle:api')->name('destroy');
    });
