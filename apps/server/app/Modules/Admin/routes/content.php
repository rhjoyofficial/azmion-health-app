<?php

declare(strict_types=1);

use App\Modules\Admin\Http\Controllers\AreaController;
use App\Modules\Admin\Http\Controllers\BrandController;
use App\Modules\Admin\Http\Controllers\RecordHistoryController;
use Illuminate\Support\Facades\Route;

// Group D (content): /admin/areas, /admin/brand and /admin/cms with their history pages (plan-WP-09 decisions 22 to 28,
// 39 to 45, 56, the route table). Every route names the admin surface (`surface` default) so the request speaks the
// staff language, carries its permission key with `can:` (decision 46: one literal route, one key) and a limiter.
// The area history page (/admin/areas/{area}/history, decision 48, plan step 4) asks the key of the areas page.

Route::prefix('admin/areas')
    ->middleware(['auth', 'device-session', 'surface:admin', 'idle'])
    ->name('admin.areas.')
    ->whereUuid('area')
    ->group(function (): void {
        $can = 'can:admin.areas.manage';

        Route::get('/', [AreaController::class, 'index'])->middleware([$can, 'throttle:api'])->defaults('surface', 'admin')->name('index');
        Route::put('coverage', [AreaController::class, 'coverage'])->middleware([$can, 'throttle:api'])->defaults('surface', 'admin')->name('coverage');
        Route::post('import', [AreaController::class, 'import'])->middleware([$can, 'throttle:upload'])->defaults('surface', 'admin')->name('import');
        Route::get('{area}/children', [AreaController::class, 'children'])->middleware([$can, 'throttle:api'])->defaults('surface', 'admin')->name('children');
        Route::get('{area}/history', [RecordHistoryController::class, 'area'])->middleware([$can, 'throttle:api'])->defaults('surface', 'admin')->name('history');
        Route::patch('{area}', [AreaController::class, 'update'])->middleware([$can, 'throttle:api'])->defaults('surface', 'admin')->name('update');
        Route::delete('{area}', [AreaController::class, 'destroy'])->middleware([$can, 'throttle:api'])->defaults('surface', 'admin')->name('destroy');
    });

// AD-38 (decisions 25 to 27, 56): ADM only. The save and the logo upload ask a fresh step-up; the upload counts against
// the limiter `upload` (the named limiter of this upload route, decision 25).
Route::prefix('admin/brand')
    ->middleware(['auth', 'device-session', 'surface:admin', 'idle'])
    ->name('admin.brand.')
    ->group(function (): void {
        $can = 'can:admin.brand.set';

        Route::get('/', [BrandController::class, 'show'])->middleware([$can, 'throttle:api'])->defaults('surface', 'admin')->name('show');
        Route::get('history', [BrandController::class, 'history'])->middleware([$can, 'throttle:api'])->defaults('surface', 'admin')->name('history');
        Route::post('preview', [BrandController::class, 'preview'])->middleware([$can, 'throttle:api'])->defaults('surface', 'admin')->name('preview');
        Route::post('logo', [BrandController::class, 'uploadLogo'])->middleware([$can, 'step_up', 'throttle:upload'])->defaults('surface', 'admin')->name('logo');
        Route::put('/', [BrandController::class, 'update'])->middleware([$can, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('update');
    });
