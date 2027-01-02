<?php

declare(strict_types=1);

// The videos of a doctor (plan-WP-23 "Routes", Doctor). The key opens the door; which doctor and which video is asked by VideoRows
// and HealthVideoPolicy, and a video of somebody else is a 404. A suspended doctor may read and take off, not send.

use App\Core\Http\Middleware\Idempotency;
use App\Core\Http\Middleware\SignedPlayAddress;
use App\Modules\Education\Http\Controllers\CaptionsController;
use App\Modules\Education\Http\Controllers\Console\MyVideosController;
use App\Modules\Education\Http\Controllers\Console\OwnPreviewController;
use App\Modules\Education\Http\Controllers\FilmUploadController;
use App\Modules\Education\Support\VideoKeys;
use Illuminate\Support\Facades\Route;

$door = ['auth', 'device-session', 'surface:console', 'idle', 'auth-page', 'can:'.VideoKeys::MANAGE_OWN];

Route::prefix('console/videos')->name('console.videos.')->middleware($door)->whereUuid('video')->group(function (): void {
    Route::get('/', [MyVideosController::class, 'index'])->middleware('throttle:api')->defaults('surface', 'console')->name('index');
    Route::post('/', [MyVideosController::class, 'store'])->middleware(['throttle:api', Idempotency::class])->defaults('surface', 'console')->name('store');
    Route::get('{video}', [MyVideosController::class, 'show'])->middleware('throttle:api')->defaults('surface', 'console')->name('show');
    Route::patch('{video}', [MyVideosController::class, 'update'])->middleware('throttle:api')->defaults('surface', 'console')->name('update');
    Route::delete('{video}', [MyVideosController::class, 'destroy'])->middleware('throttle:api')->defaults('surface', 'console')->name('destroy');

    Route::post('{video}/upload', [FilmUploadController::class, 'open'])->middleware('throttle:upload')->defaults('surface', 'console')->name('upload.open');
    Route::get('{video}/upload', [FilmUploadController::class, 'state'])->middleware('throttle:api')->defaults('surface', 'console')->name('upload.state');
    Route::delete('{video}/upload', [FilmUploadController::class, 'stop'])->middleware('throttle:api')->defaults('surface', 'console')->name('upload.stop');
    Route::put('{video}/upload/{number}', [FilmUploadController::class, 'piece'])->where('number', '[1-9][0-9]{0,3}')
        ->middleware('throttle:video_upload')->defaults('surface', 'console')->name('upload.piece');
    Route::post('{video}/upload/complete', [FilmUploadController::class, 'complete'])->middleware('throttle:api')->defaults('surface', 'console')->name('upload.complete');

    Route::post('{video}/another-film', [MyVideosController::class, 'anotherFilm'])->middleware('throttle:api')->defaults('surface', 'console')->name('another_film');
    Route::post('{video}/cover', [MyVideosController::class, 'cover'])->middleware('throttle:upload')->defaults('surface', 'console')->name('cover');
    Route::delete('{video}/cover', [MyVideosController::class, 'filmCover'])->middleware('throttle:api')->defaults('surface', 'console')->name('cover.reset');
    Route::delete('{video}/captions', [CaptionsController::class, 'destroy'])->middleware('throttle:api')->defaults('surface', 'console')->name('captions.destroy');
    Route::post('{video}/captions', [CaptionsController::class, 'store'])->middleware('throttle:upload')->defaults('surface', 'console')->name('captions');
    Route::put('{video}/public-allowed', [MyVideosController::class, 'publicAllowed'])->middleware('throttle:api')->defaults('surface', 'console')->name('public_allowed');
    Route::get('{video}/public-allowed', [MyVideosController::class, 'whatIsAllowed'])->middleware('throttle:api')->defaults('surface', 'console')->name('public_allowed.show');
    Route::post('{video}/play', [MyVideosController::class, 'play'])->middleware('throttle:video_play')->defaults('surface', 'console')->name('play');

    Route::post('{video}/submit', [MyVideosController::class, 'submit'])->middleware(['throttle:api', Idempotency::class])->defaults('surface', 'console')->name('submit');
    Route::post('{video}/take-back', [MyVideosController::class, 'takeBack'])->middleware('throttle:api')->defaults('surface', 'console')->name('take_back');
    Route::post('{video}/withdraw', [MyVideosController::class, 'withdraw'])->middleware('throttle:api')->defaults('surface', 'console')->name('withdraw');
});

// The files of the own preview. A piece is counted only when its address is signed, and asked for the own video every time.
Route::prefix('console/media')->name('console.media.videos.')->middleware($door)->group(function (): void {
    Route::get('videos/{file}', [OwnPreviewController::class, 'piece'])->whereUuid('file')
        ->middleware([SignedPlayAddress::class, 'throttle:video_play'])->defaults('surface', 'console')->name('play');
    Route::get('video-captions/{video}', [CaptionsController::class, 'show'])->whereUuid('video')
        ->middleware('throttle:video_play')->defaults('surface', 'console')->name('captions');
    Route::get('video-covers/{video}/{width}', [OwnPreviewController::class, 'cover'])->whereUuid('video')->where('width', '[0-9]{2,4}')
        ->middleware('throttle:media')->defaults('surface', 'console')->name('cover');
});
