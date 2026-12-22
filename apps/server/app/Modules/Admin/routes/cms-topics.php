<?php

declare(strict_types=1);

use App\Modules\Admin\Http\Controllers\CmsTopicController;
use Illuminate\Support\Facades\Route;

// Blog topics (plan-WP-10 decision 22a): beside the CMS they belong to, guarded exactly like the routes of cms.php (the
// admin surface, the one key admin.web_pages.edit checked before any row is read, a limiter).

Route::prefix('admin/cms')
    ->middleware(['auth', 'device-session', 'surface:admin', 'idle'])
    ->name('admin.cms.')
    ->whereUuid(['topic', 'entry'])
    ->group(function (): void {
        $can = 'can:admin.web_pages.edit';

        Route::get('topics', [CmsTopicController::class, 'index'])->middleware([$can, 'throttle:api'])->defaults('surface', 'admin')->name('topics');
        Route::post('topics', [CmsTopicController::class, 'store'])->middleware([$can, 'throttle:api'])->defaults('surface', 'admin')->name('topics.store');
        Route::patch('topics/{topic}', [CmsTopicController::class, 'update'])->middleware([$can, 'throttle:api'])->defaults('surface', 'admin')->name('topics.update');
        Route::delete('topics/{topic}', [CmsTopicController::class, 'destroy'])->middleware([$can, 'throttle:api'])->defaults('surface', 'admin')->name('topics.destroy');

        Route::put('entries/{entry}/topics', [CmsTopicController::class, 'setForEntry'])->middleware([$can, 'throttle:api'])->defaults('surface', 'admin')->name('entries.topics');
    });
