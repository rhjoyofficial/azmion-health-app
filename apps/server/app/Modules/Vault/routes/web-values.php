<?php

declare(strict_types=1);

use App\Modules\Vault\Http\Controllers\Web\ValuesController;
use App\Modules\Vault\Support\VaultPermissions;
use Illuminate\Support\Facades\Route;

// WP-18b: the measured values on the patient website (plan-WP-18, route table). A kind of value is an id in the address: its name beside a
// person would stand in the history of the browser and in the log of the web server. Whether the numbers of a report may be typed, which needs a
// key of its own, is asked by RecordValuesRequest: both come by one address.
Route::prefix('app/people/{person}/vault/values')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page'])
    ->name('app.people.vault.values.')->whereUuid(['person', 'type', 'value'])->group(function (): void {
        Route::middleware(['can:'.VaultPermissions::READ, 'throttle:api', 'person:vault_all'])->group(function (): void {
            Route::get('/', [ValuesController::class, 'index'])->name('index');
            Route::get('{type}', [ValuesController::class, 'history'])->name('history');
        });
        Route::post('/', [ValuesController::class, 'store'])->middleware(['can:'.VaultPermissions::READ, 'throttle:vault_values', 'person:vault_all'])->name('store');
        Route::delete('{value}', [ValuesController::class, 'destroy'])->middleware(['can:'.VaultPermissions::LOG_VALUE, 'throttle:api', 'person:vault_all'])->name('destroy');
    });
