<?php

declare(strict_types=1);

use App\Modules\Services\Http\Controllers\Web\LabOrderController;
use App\Modules\Services\Http\Controllers\Web\OrderController;
use App\Modules\Services\Http\Controllers\Web\PharmacyController;
use App\Modules\Services\Http\Controllers\Web\ServiceMenuController;
use App\Modules\Services\Support\ServicePermissions;
use Illuminate\Support\Facades\Route;

// The patient's side of WP-22a (plan-WP-22, route table). `person:bookings` is the only binding of {person}: a stranger's id is a 404.
// Paying is in Payments/routes/web-pay.php.
Route::prefix('app')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page'])
    ->name('app.')->whereUuid(['person', 'order'])->group(function (): void {
        $place = 'can:'.ServicePermissions::PLACE;

        // The menu names no person: both send on to the one who was picked, or to the own person.
        Route::get('services', [ServiceMenuController::class, 'services'])->middleware([$place, 'throttle:api'])->name('services');
        Route::get('orders', [ServiceMenuController::class, 'orders'])->middleware([$place, 'throttle:api'])->name('orders');

        // WP-22b (PA-62): the address names the paper and no person; the Actions ask whose it is.
        Route::whereUuid('prescription')->group(function () use ($place): void {
            $send = 'can:'.ServicePermissions::SEND_PAPER;
            Route::get('prescriptions/{prescription}/pharmacy', [PharmacyController::class, 'show'])->middleware([$place, $send, 'throttle:api'])->name('prescriptions.pharmacy');
            Route::post('prescriptions/{prescription}/pharmacy', [PharmacyController::class, 'store'])->middleware([$place, $send, 'throttle:service_orders'])->name('prescriptions.pharmacy.store');
        });

        Route::prefix('people/{person}')->name('people.')->group(function () use ($place): void {
            Route::get('services', [LabOrderController::class, 'start'])->middleware([$place, 'throttle:api', 'person:bookings'])->name('services');
            Route::get('services/lab', [LabOrderController::class, 'show'])->middleware([$place, 'throttle:api', 'person:bookings'])->name('services.lab');
            Route::post('services/lab', [LabOrderController::class, 'store'])->middleware([$place, 'throttle:service_orders', 'person:bookings'])->name('services.lab.store');
            Route::get('orders', [OrderController::class, 'index'])->middleware([$place, 'throttle:api', 'person:bookings'])->name('orders.index');
            Route::get('orders/{order}', [OrderController::class, 'show'])->middleware([$place, 'throttle:api', 'person:bookings'])->name('orders.show');
            // Never the hourly limit of placing: whoever ordered a lot can still leave all of it.
            Route::post('orders/{order}/cancel', [OrderController::class, 'cancel'])->middleware([$place, 'throttle:api', 'person:bookings'])->name('orders.cancel');
        });
    });
