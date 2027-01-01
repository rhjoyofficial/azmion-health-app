<?php

declare(strict_types=1);

use App\Modules\Booking\Http\Controllers\Web\AssistController;
use App\Modules\Booking\Support\BookingPermissions;
use Illuminate\Support\Facades\Route;

// WP-24c: who helps this person now, and the end of it by the person or a manager of the family (plan-WP-24 decision 22). `person:manage`: a
// caregiver, a reader and the health worker get the 404 of an unknown id.
Route::prefix('app/people/{person}/assist/{session}')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page', 'can:'.BookingPermissions::CHANGE, 'throttle:api', 'person:manage'])
    ->name('app.people.assist.')->whereUuid(['person', 'session'])->group(function (): void {
        Route::get('/', [AssistController::class, 'show'])->name('show');
        Route::post('end', [AssistController::class, 'end'])->name('end');
    });
