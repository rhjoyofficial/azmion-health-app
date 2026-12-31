<?php

declare(strict_types=1);

use App\Modules\Vault\Http\Controllers\Console\CriticalAlertsController;
use App\Modules\Vault\Http\Controllers\Web\PatientAlertController;
use App\Modules\Vault\Support\VaultPermissions;
use Illuminate\Support\Facades\Route;

// WP-18b: the page of an alert for the patient's side, and the desk of the doctors on duty (plan-WP-18, route table).
Route::get('app/people/{person}/vault/alerts/{alert}', [PatientAlertController::class, 'show'])->whereUuid(['person', 'alert'])->name('app.people.vault.alerts.show')
    ->middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page', 'can:'.VaultPermissions::READ, 'throttle:api', 'person:vault_all']);

// The key opens no alert by itself: who is on duty now is asked by AlertDesk, and a no is a 404.
Route::prefix('console/critical-alerts')->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page', 'can:'.VaultPermissions::ANSWER_ALERT, 'throttle:api'])
    ->name('console.critical-alerts.')->whereUuid('alert')->controller(CriticalAlertsController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('{alert}', 'show')->name('show');
        Route::post('{alert}/acknowledge', 'acknowledge')->name('acknowledge');
        Route::post('{alert}/take-over', 'takeOver')->name('take-over');
        Route::post('{alert}/outcome', 'outcome')->name('outcome');
        Route::post('{alert}/phone', 'phone')->name('phone');
    });

// A press here makes a consult (plan-WP-19 decision 21), so it has the limit of a booking.
Route::post('console/critical-alerts/{alert}/call', [CriticalAlertsController::class, 'call'])->whereUuid('alert')->name('console.critical-alerts.call')
    ->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page', 'can:'.VaultPermissions::ANSWER_ALERT, 'throttle:booking_write']);
