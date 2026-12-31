<?php

declare(strict_types=1);

// The files of the public health videos (plan-WP-10 decisions 24a and 24b). Loaded OUTSIDE the web group: no session, no
// cookie, counted per IP. SiteRobotsHeader first (decision 12); a piece is counted only when its address is signed.

use App\Core\Http\Middleware\SignedPlayAddress;
use App\Core\Http\Middleware\SiteRobotsHeader;
use App\Modules\Education\Http\Controllers\PublicVideoFileController;
use Illuminate\Support\Facades\Route;

Route::get('media/videos/{file}', [PublicVideoFileController::class, 'play'])
    ->whereUuid('file')
    ->middleware([SiteRobotsHeader::class, SignedPlayAddress::class, 'throttle:site_video'])
    ->name('public.video.play');

// The subtitles are a part of the film and counted with its pieces.
Route::get('media/video-captions/{video}', [PublicVideoFileController::class, 'captions'])
    ->whereUuid('video')
    ->middleware([SiteRobotsHeader::class, 'throttle:site_video'])
    ->name('public.video.captions');

Route::get('media/video-covers/{video}/{width}', [PublicVideoFileController::class, 'cover'])
    ->whereUuid('video')
    ->where('width', '[0-9]{2,4}')
    ->middleware([SiteRobotsHeader::class, 'throttle:media'])
    ->name('public.video.cover');
