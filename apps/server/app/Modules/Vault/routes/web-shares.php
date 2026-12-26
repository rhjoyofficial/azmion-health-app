<?php

declare(strict_types=1);

use App\Modules\Vault\Http\Controllers\Console\ConsoleVaultFileController;
use App\Modules\Vault\Http\Controllers\Console\SharedRecordsController;
use App\Modules\Vault\Http\Controllers\Web\SharesController;
use App\Modules\Vault\Support\VaultPermissions;
use Illuminate\Support\Facades\Route;

// WP-18a group D (shares): "My shares" of the patient website (plan-WP-18 decisions 39 to 43). No step-up on any of them
// (CR-29, decision 46): the Actions ask the PIN-reset cool-off instead, and stopping a share asks nothing.
Route::prefix('app/people/{person}/vault/shares')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page'])
    ->name('app.people.vault.shares.')->whereUuid(['person', 'grant', 'doctor'])->group(function (): void {
        Route::get('/', [SharesController::class, 'index'])->middleware(['can:'.VaultPermissions::READ, 'throttle:api', 'person:vault_all'])->name('index');
        Route::middleware(['can:'.VaultPermissions::SHARE, 'throttle:api', 'person:vault_all'])->group(function (): void {
            Route::get('new', [SharesController::class, 'create'])->name('new');
            Route::get('doctors', [SharesController::class, 'doctors'])->name('doctors');
            Route::get('doctors/{doctor}', [SharesController::class, 'reads'])->name('doctors.reads');
            Route::post('/', [SharesController::class, 'store'])->name('store');
            Route::post('{grant}/extend', [SharesController::class, 'extend'])->name('extend');
        });
        Route::middleware(['can:'.VaultPermissions::STOP_SHARE, 'throttle:api', 'person:vault_all'])->group(function (): void {
            Route::delete('{grant}', [SharesController::class, 'destroy'])->name('destroy');
            Route::delete('doctors/{doctor}', [SharesController::class, 'destroyDoctor'])->name('doctors.destroy');
        });
    });

// "Shared with me" of a doctor (decision 42). Never `person:`: the reason is the share, asked by VaultItemPolicy.
Route::prefix('console')->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page', 'can:'.VaultPermissions::READ])
    ->name('console.')->whereUuid(['person', 'item', 'file'])->group(function (): void {
        Route::middleware('throttle:api')->group(function (): void {
            Route::get('shared-records', [SharedRecordsController::class, 'index'])->name('shared-records.index');
            Route::get('shared-records/{person}', [SharedRecordsController::class, 'person'])->name('shared-records.person');
            Route::get('shared-records/{person}/items/{item}', [SharedRecordsController::class, 'item'])->name('shared-records.item');
        });
        Route::get('vault/files/{file}', ConsoleVaultFileController::class)->middleware('throttle:vault_files')->name('vault.files.show');
    });
