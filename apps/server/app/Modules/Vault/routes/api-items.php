<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Vault\Http\Controllers\Api\TimelineController;
use App\Modules\Vault\Http\Controllers\Api\UploadsController;
use App\Modules\Vault\Http\Controllers\Api\VaultFileController;
use App\Modules\Vault\Http\Controllers\Api\VaultItemsController;
use App\Modules\Vault\Support\VaultPermissions;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

// WP-18a group A (items): the patient app's twins of web-items.php, with the same limiters in the same buckets. `/me/...`
// is the caller's own person.
Route::middleware(['auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient', 'consent-current'])
    ->name('api.')->whereUuid(['person', 'item', 'upload'])->group(function (): void {
        $read = 'can:'.VaultPermissions::READ;
        $upload = 'can:'.VaultPermissions::UPLOAD;

        foreach (['me' => 'me.', 'profiles/{person}' => 'profiles.'] as $prefix => $name) {
            Route::prefix($prefix)->name($name)->group(function () use ($read, $upload): void {
                Route::middleware([$read, 'throttle:api', 'person:vault_all'])->group(function (): void {
                    Route::get('vault-items', [VaultItemsController::class, 'index'])->name('vault-items.index');
                    Route::get('timeline', [TimelineController::class, 'index'])->name('timeline');
                });
                Route::post('vault-items', [VaultItemsController::class, 'store'])
                    ->middleware([$upload, 'throttle:api', 'person:vault_all', Idempotency::class])->name('vault-items.store');
            });
        }

        Route::prefix('profiles/{person}')->name('profiles.')->group(function () use ($read, $upload): void {
            Route::middleware([$read, 'throttle:api', 'person:vault_all'])->group(function (): void {
                Route::get('vault-items/{item}', [VaultItemsController::class, 'show'])->name('vault-items.show');
                Route::get('vault-items/{item}/pages', [VaultItemsController::class, 'pages'])->name('vault-items.pages');
            });
            Route::patch('vault-items/{item}', [VaultItemsController::class, 'update'])
                ->middleware([$upload, 'throttle:api', 'if-match', 'person:vault_all'])->name('vault-items.update');
            Route::delete('vault-items/{item}', [VaultItemsController::class, 'destroy'])
                ->middleware(['can:'.VaultPermissions::DELETE, 'throttle:api', 'if-match', 'person:vault_all', 'step_up'])->name('vault-items.destroy');

            Route::post('uploads', [UploadsController::class, 'store'])->middleware([$upload, 'throttle:upload', 'person:vault_all'])->name('uploads.store');
            Route::post('uploads/{upload}/pages', [UploadsController::class, 'page'])->middleware([$upload, 'throttle:upload_pages', 'person:vault_all'])->name('uploads.pages.store');
            Route::post('uploads/{upload}/original', [UploadsController::class, 'original'])->middleware([$upload, 'throttle:upload', 'person:vault_all'])->name('uploads.original.store');
            Route::delete('uploads/{upload}', [UploadsController::class, 'destroy'])->middleware([$upload, 'throttle:api', 'person:vault_all'])->name('uploads.destroy');
        });
    });

// One file route for both apps: the token says whose rule is asked.
Route::get('vault/files/{file}', VaultFileController::class)->whereUuid('file')
    ->middleware(['auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient,app:doctor', 'consent-current', 'can:'.VaultPermissions::READ, 'throttle:vault_files'])
    ->name('api.vault.files.show');
