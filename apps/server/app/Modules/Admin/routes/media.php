<?php

declare(strict_types=1);

// Group D (content): the public pictures GET /brand/logo/{file} and GET /media/{file} (plan-WP-09 decisions 28 and 44).
// Loaded OUTSIDE the web group: no session, no cookie; throttle:media (counted per IP). SiteRobotsHeader first (plan-WP-10
// decision 12): search engines keep out of the pictures too while the website is closed to them.

use App\Core\Http\Middleware\SiteRobotsHeader;
use App\Modules\Admin\Http\Controllers\PublicFileController;
use Illuminate\Support\Facades\Route;

Route::get('brand/logo/{file}', [PublicFileController::class, 'logo'])
    ->whereUuid('file')
    ->middleware([SiteRobotsHeader::class, 'throttle:media'])
    ->name('public.brand.logo');

Route::get('media/{file}', [PublicFileController::class, 'media'])
    ->whereUuid('file')
    ->middleware([SiteRobotsHeader::class, 'throttle:media'])
    ->name('public.media');

// A smaller copy of a CMS picture (plan-WP-10 decision 32).
Route::get('media/{file}/{width}', [PublicFileController::class, 'variant'])
    ->whereUuid('file')
    ->where('width', '[0-9]{2,4}')
    ->middleware([SiteRobotsHeader::class, 'throttle:media'])
    ->name('public.media.variant');
