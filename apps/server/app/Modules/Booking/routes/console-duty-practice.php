<?php

declare(strict_types=1);

use App\Modules\Booking\Http\Controllers\Console\DutyDeskController;
use App\Modules\Booking\Support\BookingPermissions;
use Illuminate\Support\Facades\Route;

// "Practice: end" (plan-WP-12 decision 39). This file is read only where APP_ENV is local or testing; the Action asks again, sample mode included.
Route::post('console/duty/patients/{entry}/finish', [DutyDeskController::class, 'finish'])->name('console.duty.finish')->whereUuid('entry')
    ->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page', 'throttle:api', 'can:'.BookingPermissions::OFFER_ANSWER]);
