<?php

declare(strict_types=1);

// The health videos of the admin panel (plan-WP-23 "Routes", Staff). The key opens the door; HealthVideoPolicy says which video: a
// content editor has the company videos only, and nobody decides about an own video. A video somebody may not have is a 404.

use App\Core\Http\Middleware\Idempotency;
use App\Core\Http\Middleware\SignedPlayAddress;
use App\Modules\Education\Http\Controllers\Admin\FilmRunController;
use App\Modules\Education\Http\Controllers\Admin\PublicSwitchController;
use App\Modules\Education\Http\Controllers\Admin\ShownPersonController;
use App\Modules\Education\Http\Controllers\Admin\StaffPreviewController;
use App\Modules\Education\Http\Controllers\Admin\VideoLibraryController;
use App\Modules\Education\Http\Controllers\Admin\VideoReportsController;
use App\Modules\Education\Http\Controllers\Admin\VideoReviewController;
use App\Modules\Education\Http\Controllers\Admin\VideoTopicsController;
use App\Modules\Education\Http\Controllers\CaptionsController;
use App\Modules\Education\Http\Controllers\FilmUploadController;
use App\Modules\Education\Support\VideoKeys;
use Illuminate\Support\Facades\Route;

$door = ['auth', 'device-session', 'surface:admin', 'idle', 'auth-page'];
$read = 'can:'.VideoKeys::READ_REPORTS;
$company = 'can:'.VideoKeys::UPLOAD_COMPANY;
$decide = 'can:'.VideoKeys::DECIDE;
$moderate = 'can:'.VideoKeys::MODERATE;
$topics = array_map(static fn (string $key): string => 'can:'.$key, VideoKeys::TOPICS);
$watch = 'can_any:'.VideoKeys::UPLOAD_COMPANY.','.VideoKeys::DECIDE;

Route::prefix('admin/videos')->name('admin.videos.')->middleware($door)->whereUuid(['video', 'topic'])
    ->group(function () use ($read, $company, $decide, $moderate, $topics, $watch): void {
        Route::get('/', [VideoLibraryController::class, 'index'])->middleware([$read, 'throttle:api'])->defaults('surface', 'admin')->name('index');
        Route::post('/', [VideoLibraryController::class, 'store'])->middleware([$company, 'throttle:api', Idempotency::class])->defaults('surface', 'admin')->name('store');

        Route::get('review', [VideoReviewController::class, 'index'])->middleware([$decide, 'throttle:api'])->defaults('surface', 'admin')->name('review.index');
        Route::post('{video}/review', [VideoReviewController::class, 'store'])->middleware([$decide, 'throttle:api', Idempotency::class])->defaults('surface', 'admin')->name('review.store');

        Route::get('reports', [VideoReportsController::class, 'index'])->middleware([$read, 'throttle:api'])->defaults('surface', 'admin')->name('reports.index');
        Route::post('{video}/reports/answer', [VideoReportsController::class, 'answer'])->middleware([$moderate, 'throttle:api', Idempotency::class])->defaults('surface', 'admin')->name('reports.answer');

        Route::get('topics', [VideoTopicsController::class, 'index'])->middleware([...$topics, 'throttle:api'])->defaults('surface', 'admin')->name('topics.index');
        Route::post('topics', [VideoTopicsController::class, 'store'])->middleware([...$topics, 'throttle:api'])->defaults('surface', 'admin')->name('topics.store');
        Route::patch('topics/{topic}', [VideoTopicsController::class, 'update'])->middleware([...$topics, 'throttle:api'])->defaults('surface', 'admin')->name('topics.update');

        Route::get('{video}', [VideoLibraryController::class, 'show'])->middleware([$read, 'throttle:api'])->defaults('surface', 'admin')->name('show');
        Route::get('{video}/history', [VideoLibraryController::class, 'history'])->middleware([$read, 'throttle:api'])->defaults('surface', 'admin')->name('history');
        Route::patch('{video}', [VideoLibraryController::class, 'update'])->middleware([$company, 'throttle:api'])->defaults('surface', 'admin')->name('update');
        Route::delete('{video}', [VideoLibraryController::class, 'destroy'])->middleware([$company, 'throttle:api'])->defaults('surface', 'admin')->name('destroy');

        Route::post('{video}/upload', [FilmUploadController::class, 'open'])->middleware([$company, 'throttle:upload'])->defaults('surface', 'admin')->name('upload.open');
        Route::get('{video}/upload', [FilmUploadController::class, 'state'])->middleware([$company, 'throttle:api'])->defaults('surface', 'admin')->name('upload.state');
        Route::delete('{video}/upload', [FilmUploadController::class, 'stop'])->middleware([$company, 'throttle:api'])->defaults('surface', 'admin')->name('upload.stop');
        Route::put('{video}/upload/{number}', [FilmUploadController::class, 'piece'])->where('number', '[1-9][0-9]{0,3}')
            ->middleware([$company, 'throttle:video_upload'])->defaults('surface', 'admin')->name('upload.piece');
        Route::post('{video}/upload/complete', [FilmUploadController::class, 'complete'])->middleware([$company, 'throttle:api'])->defaults('surface', 'admin')->name('upload.complete');

        Route::post('{video}/another-film', [VideoLibraryController::class, 'anotherFilm'])->middleware([$company, 'throttle:api'])->defaults('surface', 'admin')->name('another_film');
        Route::post('{video}/cover', [VideoLibraryController::class, 'cover'])->middleware([$company, 'throttle:upload'])->defaults('surface', 'admin')->name('cover');
        Route::delete('{video}/cover', [VideoLibraryController::class, 'filmCover'])->middleware([$company, 'throttle:api'])->defaults('surface', 'admin')->name('cover.reset');
        Route::delete('{video}/captions', [CaptionsController::class, 'destroy'])->middleware([$company, 'throttle:api'])->defaults('surface', 'admin')->name('captions.destroy');
        Route::put('{video}/public', PublicSwitchController::class)->middleware(['can:'.VideoKeys::EDIT_WEBSITE, 'throttle:api'])->defaults('surface', 'admin')->name('public');
        Route::post('{video}/captions', [CaptionsController::class, 'store'])->middleware([$company, 'throttle:upload'])->defaults('surface', 'admin')->name('captions');
        Route::post('{video}/play', [StaffPreviewController::class, 'play'])->middleware([$watch, 'throttle:video_play'])->defaults('surface', 'admin')->name('play');

        Route::post('{video}/run/try-again', [FilmRunController::class, 'tryAgain'])->middleware([$moderate, 'throttle:api'])->defaults('surface', 'admin')->name('run.try_again');
        Route::post('{video}/run/give-up', [FilmRunController::class, 'giveUp'])->middleware([$moderate, 'throttle:api'])->defaults('surface', 'admin')->name('run.give_up');

        Route::post('{video}/unpublish', [VideoLibraryController::class, 'unpublish'])->middleware([$moderate, 'throttle:api'])->defaults('surface', 'admin')->name('unpublish');
        Route::post('{video}/person-shown', [ShownPersonController::class, 'store'])->middleware([$moderate, 'throttle:api'])->defaults('surface', 'admin')->name('person_shown');
        Route::post('{video}/publish-again', [VideoLibraryController::class, 'publishAgain'])->middleware([$moderate, 'throttle:api'])->defaults('surface', 'admin')->name('publish_again');
    });

// The files of the pages above. A piece is counted only when its address is signed, and the policy is asked for every piece.
Route::prefix('admin/media')->name('admin.media.videos.')->middleware($door)->group(function () use ($read, $watch): void {
    Route::get('videos/{file}', [StaffPreviewController::class, 'piece'])->whereUuid('file')
        ->middleware([$watch, SignedPlayAddress::class, 'throttle:video_play'])->defaults('surface', 'admin')->name('play');
    Route::get('video-captions/{video}', [CaptionsController::class, 'show'])->whereUuid('video')
        ->middleware([$watch, 'throttle:video_play'])->defaults('surface', 'admin')->name('captions');
    Route::get('video-covers/{video}/{width}', [StaffPreviewController::class, 'cover'])->whereUuid('video')->where('width', '[0-9]{2,4}')
        ->middleware([$read, 'throttle:media'])->defaults('surface', 'admin')->name('cover');
});
