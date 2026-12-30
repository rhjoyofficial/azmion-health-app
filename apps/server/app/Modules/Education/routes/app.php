<?php

declare(strict_types=1);

// The health videos of a signed-in patient (plan-WP-23 "Routes", Patient web). The key opens the door; ReadVideos says which video is there.
// A video that is not shown, unknown or switched off is one 404.

use App\Core\Http\Middleware\Idempotency;
use App\Core\Http\Middleware\SignedPlayAddress;
use App\Modules\Education\Http\Controllers\Media\VideoMediaController;
use App\Modules\Education\Http\Controllers\Patient\VideoReportController;
use App\Modules\Education\Http\Controllers\Patient\VideosController;
use App\Modules\Education\Support\VideoKeys;
use App\Modules\Education\Support\WatchPages;
use Illuminate\Support\Facades\Route;

Route::prefix('app')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page', 'can:'.VideoKeys::WATCH])
    ->whereUuid(['video', 'file'])->where(['width' => '[0-9]{2,4}'])->group(function (): void {
        Route::prefix('videos')->name('app.videos.')->group(function (): void {
            Route::get('/', [VideosController::class, 'index'])->middleware('throttle:api')->defaults('surface', 'app')->name('index');
            Route::get('{video}', [VideosController::class, 'show'])->middleware('throttle:api')->defaults('surface', 'app')->name('show');
            Route::post('{video}/play', [VideosController::class, 'play'])->middleware('throttle:video_play')->defaults('surface', 'app')->name('play');
            Route::post('{video}/complete', [VideosController::class, 'complete'])->middleware('throttle:api')->defaults('surface', 'app')->name('complete');
            Route::post('{video}/reports', VideoReportController::class)->middleware(['can:'.VideoKeys::REPORT, 'throttle:video_reports', Idempotency::class])->defaults('surface', 'app')->name('reports.store');
        });

        Route::get('media/videos/{file}', [VideoMediaController::class, 'piece'])->middleware([SignedPlayAddress::class, 'throttle:video_play'])->defaults('surface', 'app')->name(WatchPages::PLAY_ROUTE);
        Route::get('media/video-captions/{video}', [VideoMediaController::class, 'captions'])->middleware('throttle:video_play')->defaults('surface', 'app')->name('app.media.video-captions.show');
        Route::get('media/video-covers/{video}/{width}', [VideoMediaController::class, 'cover'])->middleware('throttle:media')->defaults('surface', 'app')->name('app.media.video-covers.show');
    });
