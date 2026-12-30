<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Booking\Http\Controllers\Api\DutyQueueController;
use App\Modules\Booking\Support\BookingPermissions;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

// WP-12b group G, the duty desk in the doctor app (spec/05 lines 396 to 400), below `api/v1`: the Actions of routes/console-duty.php.
// `auth-page`: no answer is kept (no-store).
Route::prefix('duty')->name('api.duty.')->whereUuid('entry')
    ->middleware(['auth:sanctum', 'token-fresh', CheckAbilities::class.':app:doctor', 'consent-current', 'auth-page'])->group(function (): void {
        $answer = 'can:'.BookingPermissions::OFFER_ANSWER;

        Route::get('queue', [DutyQueueController::class, 'queue'])->middleware(['can:'.BookingPermissions::QUEUE_READ_OWN, 'throttle:api'])->name('queue');
        Route::get('offers/current', [DutyQueueController::class, 'current'])->middleware([$answer, 'throttle:api'])->name('offers.current');
        Route::post('offers/{entry}/accept', [DutyQueueController::class, 'accept'])->middleware([$answer, 'throttle:api', Idempotency::class])->name('offers.accept');
        Route::post('offers/{entry}/decline', [DutyQueueController::class, 'decline'])->middleware([$answer, 'throttle:api', Idempotency::class])->name('offers.decline');
    });
