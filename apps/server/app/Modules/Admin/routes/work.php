<?php

declare(strict_types=1);

use App\Modules\Admin\Http\Controllers\MetricsController;
use App\Modules\Admin\Http\Controllers\ReportController;
use App\Modules\Admin\Http\Controllers\ReportFileController;
use App\Modules\Admin\Metrics\ReadStaffHome;
use App\Modules\Admin\Reports\Question;
use Illuminate\Support\Facades\Route;

// The numbers of the first page, and the reports (plan-WP-24 "Routes"). The first page itself is `/admin` of Foundation.
Route::prefix('admin')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'throttle:api'])->name('admin.')->group(function (): void {
    Route::post('metrics/{day}/again', [MetricsController::class, 'again'])->where('day', '\d{4}-\d{2}-\d{2}')
        ->middleware('can:'.ReadStaffHome::RIGHT)->defaults('surface', 'admin')->name('metrics.again');

    // The reports, and each of them as a file for whoever ordered it.
    Route::middleware('can:'.Question::RIGHT)->group(function (): void {
        Route::get('reports', [ReportController::class, 'index'])->defaults('surface', 'admin')->name('reports.index');
        Route::get('reports/{report}', [ReportController::class, 'show'])->where('report', '[a-z_]{1,40}')->defaults('surface', 'admin')->name('reports.show');
    });
    Route::middleware('can:'.Question::EXPORT_RIGHT)->group(function (): void {
        Route::get('exports', [ReportFileController::class, 'index'])->defaults('surface', 'admin')->name('exports.index');
        Route::post('exports', [ReportFileController::class, 'store'])->middleware('throttle:exports')->defaults('surface', 'admin')->name('exports.store');
        Route::get('exports/{export}/file', [ReportFileController::class, 'open'])->whereUuid('export')->defaults('surface', 'admin')->name('exports.open');
        Route::get('exports/{export}/file/{file}', [ReportFileController::class, 'file'])->whereUuid(['export', 'file'])->defaults('surface', 'admin')->name('exports.file');
    });
});
