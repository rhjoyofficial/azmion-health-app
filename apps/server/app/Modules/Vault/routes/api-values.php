<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Vault\Http\Controllers\Api\ObservationsController;
use App\Modules\Vault\Support\VaultPermissions;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

// WP-18b: the patient app's twins of web-values.php, with the same limiters in the same buckets.
Route::middleware(['auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient', 'consent-current'])
    ->name('api.')->whereUuid(['person', 'value'])->group(function (): void {
        foreach (['me' => 'me.', 'profiles/{person}' => 'profiles.'] as $prefix => $name) {
            Route::prefix($prefix)->name($name)->group(function (): void {
                Route::get('observations', [ObservationsController::class, 'index'])->middleware(['can:'.VaultPermissions::READ, 'throttle:api', 'person:vault_all'])->name('observations.index');
                Route::post('observations', [ObservationsController::class, 'store'])
                    ->middleware(['can:'.VaultPermissions::READ, 'throttle:vault_values', 'person:vault_all', Idempotency::class])->name('observations.store');
            });
        }
        // The same list for everybody: it names no person.
        Route::get('observation-types', [ObservationsController::class, 'kinds'])->middleware(['can:'.VaultPermissions::READ, 'throttle:api'])->name('observation-types');
        Route::delete('profiles/{person}/observations/{value}', [ObservationsController::class, 'destroy'])
            ->middleware(['can:'.VaultPermissions::LOG_VALUE, 'throttle:api', 'person:vault_all'])->name('profiles.observations.destroy');
    });
