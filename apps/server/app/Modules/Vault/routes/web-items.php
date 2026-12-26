<?php

declare(strict_types=1);

use App\Modules\Vault\Http\Controllers\Web\TimelineController;
use App\Modules\Vault\Http\Controllers\Web\VaultController;
use App\Modules\Vault\Http\Controllers\Web\VaultFileController;
use App\Modules\Vault\Http\Controllers\Web\VaultUploadController;
use App\Modules\Vault\Http\Middleware\BackToRecords;
use App\Modules\Vault\Support\VaultPermissions;
use Illuminate\Support\Facades\Route;

// WP-18a group A (items): uploads, items and the timeline of the patient website (plan-WP-18, route table). `person:vault_all`
// is the only binding of {person}; what a caregiver or an adult with a share may do there is asked by VaultAccess.
Route::prefix('app')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page'])
    ->name('app.')->whereUuid(['person', 'item', 'upload', 'file'])->group(function (): void {
        $read = 'can:'.VaultPermissions::READ;
        $upload = 'can:'.VaultPermissions::UPLOAD;

        // Without {person} the binding takes the viewer's own.
        Route::get('vault', [VaultController::class, 'home'])->middleware([$read, 'throttle:api', 'person:vault_all'])->name('vault');
        // The link names the file; the item it belongs to, and so the person, is found behind the signature.
        Route::get('vault/files/{file}', VaultFileController::class)->middleware([$read, 'throttle:vault_files'])->name('vault.files.show');

        Route::prefix('people/{person}/vault')->name('people.vault.')->group(function () use ($read, $upload): void {
            Route::middleware([$read, 'throttle:api', 'person:vault_all'])->group(function (): void {
                Route::get('/', [VaultController::class, 'index'])->name('index');
                Route::get('items/{item}', [VaultController::class, 'show'])->middleware(BackToRecords::class)->name('items.show');
                Route::get('timeline', [TimelineController::class, 'index'])->name('timeline');
            });
            Route::middleware([$upload, 'throttle:api', 'person:vault_all'])->group(function (): void {
                Route::get('add', [VaultController::class, 'create'])->name('add');
                Route::post('items', [VaultController::class, 'store'])->name('items.store');
                Route::patch('items/{item}', [VaultController::class, 'update'])->middleware(BackToRecords::class)->name('items.update');
                Route::delete('uploads/{upload}', [VaultUploadController::class, 'destroy'])->name('uploads.destroy');
            });
            Route::post('uploads', [VaultUploadController::class, 'store'])->middleware([$upload, 'throttle:upload', 'person:vault_all'])->name('uploads.store');
            Route::post('uploads/{upload}/pages', [VaultUploadController::class, 'page'])->middleware([$upload, 'throttle:upload_pages', 'person:vault_all'])->name('uploads.pages.store');
            Route::post('uploads/{upload}/original', [VaultUploadController::class, 'original'])->middleware([$upload, 'throttle:upload', 'person:vault_all'])->name('uploads.original.store');
            Route::delete('items/{item}', [VaultController::class, 'destroy'])
                ->middleware(['can:'.VaultPermissions::DELETE, 'throttle:api', 'person:vault_all', BackToRecords::class, 'step_up'])->name('items.destroy');
        });
    });
