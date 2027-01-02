<?php

declare(strict_types=1);

use App\Modules\Vault\Http\Controllers\Api\DutyAlertsController;
use App\Modules\Vault\Support\VaultPermissions;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

// WP-18b: the doctor app's twins of the desk in web-alerts.php.
Route::prefix('duty/critical-alerts')->middleware(['auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:doctor', 'consent-current', 'can:'.VaultPermissions::ANSWER_ALERT, 'throttle:api'])
    ->name('api.duty.critical-alerts.')->whereUuid('alert')->controller(DutyAlertsController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('{alert}', 'show')->name('show');
        Route::post('{alert}/acknowledge', 'acknowledge')->name('acknowledge');
        Route::post('{alert}/take-over', 'takeOver')->name('take-over');
        Route::post('{alert}/outcome', 'outcome')->name('outcome');
        Route::post('{alert}/phone', 'phone')->name('phone');
    });
