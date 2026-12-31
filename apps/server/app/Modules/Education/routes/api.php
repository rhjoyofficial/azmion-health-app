<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Core\Http\Middleware\SignedPlayAddress;
use App\Modules\Education\Http\Controllers\Api\VideosController;
use App\Modules\Education\Http\Controllers\Media\VideoMediaController;
use App\Modules\Education\Http\Controllers\Patient\VideoReportController;
use App\Modules\Education\Support\VideoKeys;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

// The health videos of the patient app below `api/v1` (spec/05 M16): the Actions, requests and limits of the website of a signed-in
// person. The files are asked with the same token; what plays a film sends it with every piece.
Route::middleware(['auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient', 'consent-current', 'auth-page', 'can:'.VideoKeys::WATCH])
    ->name('api.')->whereUuid(['video', 'file'])->group(function (): void {
        Route::get('videos', [VideosController::class, 'index'])->middleware('throttle:api')->name('videos.index');
        Route::get('videos/topics', [VideosController::class, 'topics'])->middleware('throttle:api')->name('videos.topics');
        Route::get('videos/{video}', [VideosController::class, 'show'])->middleware('throttle:api')->name('videos.show');
        Route::get('videos/{video}/stream', [VideosController::class, 'stream'])->middleware('throttle:video_play')->name('videos.stream');
        Route::post('videos/{video}/events', [VideosController::class, 'event'])->middleware('throttle:api')->name('videos.events.store');
        Route::post('videos/{video}/reports', VideoReportController::class)->middleware(['can:'.VideoKeys::REPORT, 'throttle:video_reports', Idempotency::class])->name('videos.reports.store');

        Route::get('media/videos/{file}', [VideoMediaController::class, 'piece'])->middleware([SignedPlayAddress::class, 'throttle:video_play'])->name('media.videos.play');
        Route::get('media/video-captions/{video}', [VideoMediaController::class, 'captions'])->middleware('throttle:video_play')->name('media.video-captions.show');
        Route::get('media/video-covers/{video}/{width}', [VideoMediaController::class, 'cover'])->where('width', '[0-9]{2,4}')->middleware('throttle:media')->name('media.video-covers.show');
    });
