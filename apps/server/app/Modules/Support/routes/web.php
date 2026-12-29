<?php

declare(strict_types=1);

use App\Modules\Support\Http\Controllers\NoticeController;
use App\Modules\Support\Support\SupportPermissions;
use Illuminate\Support\Facades\Route;

// WP-15a, the notice centre: only the own notices, so no address names anybody.
Route::prefix('app')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page', 'can:'.SupportPermissions::NOTICES, 'throttle:api'])
    ->name('app.notices.')->group(function (): void {
        Route::get('notices', [NoticeController::class, 'index'])->name('index');
        Route::post('notices/read', [NoticeController::class, 'read'])->name('read');
    });
