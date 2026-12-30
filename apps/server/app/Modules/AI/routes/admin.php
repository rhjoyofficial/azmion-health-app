<?php

declare(strict_types=1);

use App\Modules\AI\Actions\ShowAiOffice;
use App\Modules\AI\Http\Controllers\Admin\AiOfficeController;
use Illuminate\Support\Facades\Route;

// WP-20a, AD-31 (plan-WP-20, "Routes"). The switches themselves are written on their pages under /admin/settings (WP-09).
Route::prefix('admin/ai')->middleware(['auth', 'device-session', 'surface:admin', 'idle'])->name('admin.ai.')->group(function (): void {
    Route::get('/', [AiOfficeController::class, 'show'])
        ->middleware(['can_any:'.ShowAiOffice::CHANGE.','.ShowAiOffice::USAGE, 'throttle:api'])->defaults('surface', 'admin')->name('show');
    // Money of the house: six in an hour, and only for those who may also change any setting.
    Route::post('test', [AiOfficeController::class, 'try'])
        ->middleware(['can:'.ShowAiOffice::CHANGE, 'can:settings.edit', 'throttle:6,60'])->defaults('surface', 'admin')->name('test');
});
