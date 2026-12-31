<?php

declare(strict_types=1);

use App\Modules\Admin\Http\Controllers\MetricsController;
use App\Modules\Admin\Metrics\ReadStaffHome;
use Illuminate\Support\Facades\Route;

// The numbers of the first page (plan-WP-24 "Routes"). The page itself is `/admin` of Foundation.
Route::prefix('admin')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'throttle:api'])->name('admin.')->group(function (): void {
    Route::post('metrics/{day}/again', [MetricsController::class, 'again'])->where('day', '\d{4}-\d{2}-\d{2}')
        ->middleware('can:'.ReadStaffHome::RIGHT)->defaults('surface', 'admin')->name('metrics.again');
});
