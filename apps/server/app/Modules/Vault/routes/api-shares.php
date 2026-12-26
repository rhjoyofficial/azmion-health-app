<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Vault\Http\Controllers\Api\SharedWithMeController;
use App\Modules\Vault\Http\Controllers\Api\SharesController;
use App\Modules\Vault\Support\VaultPermissions;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

// WP-18a group D (shares): the app twins of web-shares.php (plan-WP-18 decisions 39 to 43). No step-up (CR-29).
Route::middleware(['auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient', 'consent-current'])
    ->name('api.')->whereUuid(['person', 'grant'])->group(function (): void {
        foreach (['me' => 'me.', 'profiles/{person}' => 'profiles.'] as $prefix => $name) {
            Route::prefix($prefix)->name($name)->group(function (): void {
                Route::get('shares', [SharesController::class, 'index'])->middleware(['can:'.VaultPermissions::READ, 'throttle:api', 'person:vault_all'])->name('shares.index');
                Route::post('shares', [SharesController::class, 'store'])
                    ->middleware(['can:'.VaultPermissions::SHARE, 'throttle:api', 'person:vault_all', Idempotency::class])->name('shares.store');
            });
        }
        Route::post('profiles/{person}/shares/{grant}/extend', [SharesController::class, 'extend'])
            ->middleware(['can:'.VaultPermissions::SHARE, 'throttle:api', 'person:vault_all'])->name('profiles.shares.extend');
        Route::delete('profiles/{person}/shares/{grant}', [SharesController::class, 'destroy'])
            ->middleware(['can:'.VaultPermissions::STOP_SHARE, 'throttle:api', 'person:vault_all'])->name('profiles.shares.destroy');
    });

// The doctor app: "Shared with me". Never `person:`: the reason is the share, asked by VaultItemPolicy.
Route::prefix('doctor/shared-with-me')->middleware(['auth:sanctum', 'token-fresh', CheckAbilities::class.':app:doctor', 'consent-current', 'can:'.VaultPermissions::READ, 'throttle:api'])
    ->name('api.doctor.shared-with-me.')->whereUuid(['person', 'item'])->group(function (): void {
        Route::get('/', [SharedWithMeController::class, 'index'])->name('index');
        Route::get('{person}/items', [SharedWithMeController::class, 'items'])->name('items');
        Route::get('{person}/items/{item}', [SharedWithMeController::class, 'item'])->name('item');
    });
