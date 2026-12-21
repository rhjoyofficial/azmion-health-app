<?php

declare(strict_types=1);

// Group D (content): the public pictures GET /brand/logo/{file} and GET /media/{file} (plan-WP-09 decisions 28 and 44).
// Loaded OUTSIDE the web group: no session, no cookie; throttle:media only (counted per IP).

use App\Modules\Admin\Http\Controllers\PublicFileController;
use Illuminate\Support\Facades\Route;

Route::get('brand/logo/{file}', [PublicFileController::class, 'logo'])
    ->whereUuid('file')
    ->middleware('throttle:media')
    ->name('public.brand.logo');

Route::get('media/{file}', [PublicFileController::class, 'media'])
    ->whereUuid('file')
    ->middleware('throttle:media')
    ->name('public.media');
