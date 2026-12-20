<?php

declare(strict_types=1);

// Group D (content): GET /api/v1/meta/app-config, /api/v1/cms/pages/{slug}, /api/v1/cms/posts and
// /api/v1/cms/posts/{slug}, public, throttle:public (plan-WP-09 decisions 28 and 45).

use App\Modules\Web\Http\Controllers\Api\AppConfigController;
use App\Modules\Web\Http\Controllers\Api\PublicCmsController;
use Illuminate\Support\Facades\Route;

Route::get('meta/app-config', AppConfigController::class)
    ->middleware('throttle:public')
    ->name('api.meta.app_config');

// Group E (cms): the public CMS reads (plan-WP-09 decision 45, spec/05 M15). A slug off the pattern never matches.
Route::get('cms/pages/{slug}', [PublicCmsController::class, 'page'])
    ->where('slug', '[a-z0-9]+(-[a-z0-9]+)*')
    ->middleware('throttle:public')
    ->name('api.cms.page');
Route::get('cms/posts', [PublicCmsController::class, 'posts'])
    ->middleware('throttle:public')
    ->name('api.cms.posts');
Route::get('cms/posts/{slug}', [PublicCmsController::class, 'post'])
    ->where('slug', '[a-z0-9]+(-[a-z0-9]+)*')
    ->middleware('throttle:public')
    ->name('api.cms.post');
