<?php

declare(strict_types=1);

use App\Modules\Vault\Http\Controllers\Web\ValuesController;
use App\Modules\Vault\Support\VaultPermissions;
use Illuminate\Support\Facades\Route;

// WP-18b: the measured values on the patient website (plan-WP-18, route table). Whether the numbers of a report may be typed, which needs a
// key of its own, is asked by RecordValuesRequest: both come by one address.
Route::prefix('app/people/{person}/vault/values')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page'])
    ->name('app.people.vault.values.')->whereUuid(['person', 'value'])->where(['code' => '[a-z][a-z0-9_]{0,40}'])->group(function (): void {
        Route::middleware(['can:'.VaultPermissions::READ, 'throttle:api', 'person:vault_all'])->group(function (): void {
            Route::get('/', [ValuesController::class, 'index'])->name('index');
            Route::get('{code}', [ValuesController::class, 'history'])->name('history');
        });
        Route::post('/', [ValuesController::class, 'store'])->middleware(['can:'.VaultPermissions::READ, 'throttle:vault_values', 'person:vault_all'])->name('store');
        Route::delete('{value}', [ValuesController::class, 'destroy'])->middleware(['can:'.VaultPermissions::LOG_VALUE, 'throttle:api', 'person:vault_all'])->name('destroy');
    });
