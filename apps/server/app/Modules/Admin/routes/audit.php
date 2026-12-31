<?php

declare(strict_types=1);

use App\Modules\Admin\Http\Controllers\AuditController;
use App\Modules\Admin\Support\Audit\AuditReaders;
use Illuminate\Support\Facades\Route;

// The audit log and who looked at recordings (plan-WP-24 decisions 18 and 19).
Route::prefix('admin')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'can:'.AuditReaders::READ, 'throttle:api'])->name('admin.')->group(function (): void {
    Route::get('audit', [AuditController::class, 'index'])->name('audit.index');
    Route::post('audit/search', [AuditController::class, 'search'])->name('audit.search');
    Route::get('recording-views', [AuditController::class, 'recordings'])->name('recording-views');
});
