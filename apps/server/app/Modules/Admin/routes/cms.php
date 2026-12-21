<?php

declare(strict_types=1);

use App\Modules\Admin\Http\Controllers\CmsController;
use App\Modules\Admin\Http\Controllers\CmsImageController;
use App\Modules\Admin\Http\Controllers\RecordHistoryController;
use Illuminate\Support\Facades\Route;

// Group E (cms): /admin/cms, AD-39 pages and AD-40 posts (plan-WP-09 decisions 39 to 45 with 42a, the route table).
// Every route names the admin surface (`surface` default) so the request speaks the staff language, carries the one
// key admin.web_pages.edit with `can:` (decision 46: one literal route, one key; checked before any entry is read)
// and a limiter. Clearing a legal draft and "Publish as final" also need settings.edit and a fresh step-up, checked
// by their Actions (a set of the flag and a plain publish need neither). The entry history page
// (/admin/cms/entries/{entry}/history, decision 48, plan step 4) asks the same key.

Route::prefix('admin/cms')
    ->middleware(['auth', 'device-session', 'surface:admin', 'idle'])
    ->name('admin.cms.')
    ->whereUuid(['entry', 'version', 'file'])
    ->group(function (): void {
        $can = 'can:admin.web_pages.edit';

        Route::get('pages', [CmsController::class, 'index'])->middleware([$can, 'throttle:api'])->defaults('surface', 'admin')->defaults('cmsType', 'pages')->name('pages');
        Route::get('posts', [CmsController::class, 'index'])->middleware([$can, 'throttle:api'])->defaults('surface', 'admin')->defaults('cmsType', 'posts')->name('posts');
        Route::post('pages', [CmsController::class, 'store'])->middleware([$can, 'throttle:api'])->defaults('surface', 'admin')->defaults('cmsType', 'pages')->name('pages.store');
        Route::post('posts', [CmsController::class, 'store'])->middleware([$can, 'throttle:api'])->defaults('surface', 'admin')->defaults('cmsType', 'posts')->name('posts.store');

        Route::get('entries/{entry}', [CmsController::class, 'show'])->middleware([$can, 'throttle:api'])->defaults('surface', 'admin')->name('entries.show');
        Route::get('entries/{entry}/history', [RecordHistoryController::class, 'cmsEntry'])->middleware([$can, 'throttle:api'])->defaults('surface', 'admin')->name('entries.history');
        Route::post('entries/{entry}/versions', [CmsController::class, 'saveVersion'])->middleware([$can, 'throttle:api'])->defaults('surface', 'admin')->name('entries.versions');
        Route::post('entries/{entry}/restore/{version}', [CmsController::class, 'restore'])->middleware([$can, 'throttle:api'])->defaults('surface', 'admin')->name('entries.restore');
        Route::post('entries/{entry}/publish', [CmsController::class, 'publish'])->middleware([$can, 'throttle:api'])->defaults('surface', 'admin')->name('entries.publish');
        Route::post('entries/{entry}/unpublish', [CmsController::class, 'unpublish'])->middleware([$can, 'throttle:api'])->defaults('surface', 'admin')->name('entries.unpublish');
        Route::post('entries/{entry}/legal-draft', [CmsController::class, 'legalDraft'])->middleware([$can, 'throttle:api'])->defaults('surface', 'admin')->name('entries.legal_draft');
        Route::patch('entries/{entry}/order', [CmsController::class, 'order'])->middleware([$can, 'throttle:api'])->defaults('surface', 'admin')->name('entries.order');

        Route::post('images', [CmsImageController::class, 'upload'])->middleware([$can, 'throttle:upload'])->defaults('surface', 'admin')->name('images.upload');
        Route::delete('images/{file}', [CmsImageController::class, 'destroy'])->middleware([$can, 'throttle:api'])->defaults('surface', 'admin')->name('images.destroy');
    });
