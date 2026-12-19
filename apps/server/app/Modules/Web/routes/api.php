<?php

declare(strict_types=1);

// Group D (content): GET /api/v1/meta/app-config, /api/v1/cms/pages/{slug}, /api/v1/cms/posts and
// /api/v1/cms/posts/{slug}, public, throttle:public (plan-WP-09 decisions 28 and 45).

use App\Modules\Web\Http\Controllers\Api\AppConfigController;
use Illuminate\Support\Facades\Route;

Route::get('meta/app-config', AppConfigController::class)
    ->middleware('throttle:public')
    ->name('api.meta.app_config');
