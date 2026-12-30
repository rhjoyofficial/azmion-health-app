<?php

declare(strict_types=1);

use App\Core\Http\Middleware\SignedPlayAddress;
use App\Modules\Calls\Http\Controllers\Admin\StaffRecordingController;
use App\Modules\Calls\Http\Controllers\RecordingController;
use App\Modules\Calls\Http\Controllers\RecordingListController;
use App\Modules\Calls\Support\CallPermissions;
use Illuminate\Support\Facades\Route;

// Watching a recording (plan-WP-16, routes). MayWatch decides behind each address and for every MB. The addresses of the films are signed
// and hold the file alone; nothing here is ever a download.
$watch = 'can:'.CallPermissions::WATCH;

Route::middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page', $watch])->name('app.')->group(function (): void {
    Route::prefix('app/people/{person}/consults/{consult}/recording')->middleware('person:recordings')->whereUuid(['person', 'consult'])
        ->name('people.consults.recording.')->group(function (): void {
            Route::get('/', [RecordingController::class, 'show'])->middleware('throttle:api')->name('show');
            Route::post('/', [RecordingController::class, 'play'])->middleware('throttle:video_play')->name('play');
            Route::post('close', [RecordingController::class, 'close'])->middleware('throttle:api')->name('close');
        });
    Route::get('app/people/{person}/recordings', RecordingListController::class)->middleware(['person:recordings', 'throttle:api'])->whereUuid('person')->name('people.recordings');
    Route::get('app/media/recordings/{file}', [RecordingController::class, 'piece'])->whereUuid('file')
        ->middleware([SignedPlayAddress::class, 'throttle:video_play'])->name('media.recordings.play');
});

Route::middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page', $watch])->name('console.')->group(function (): void {
    Route::prefix('console/consults/{consult}/recording')->whereUuid('consult')->name('consults.recording.')->group(function (): void {
        Route::get('/', [RecordingController::class, 'show'])->middleware('throttle:api')->name('show');
        Route::post('/', [RecordingController::class, 'play'])->middleware('throttle:video_play')->name('play');
        Route::post('close', [RecordingController::class, 'close'])->middleware('throttle:api')->name('close');
    });
    // A supervisor is a doctor, and the complaint they handle lies on the console.
    Route::prefix('console/recordings/{recording}')->whereUuid('recording')->name('recordings.')->group(function (): void {
        Route::post('open', [StaffRecordingController::class, 'open'])->middleware('throttle:video_play')->name('open');
        Route::post('close', [StaffRecordingController::class, 'close'])->middleware('throttle:api')->name('close');
    });
    Route::get('console/media/recordings/{file}', [RecordingController::class, 'piece'])->whereUuid('file')
        ->middleware([SignedPlayAddress::class, 'throttle:video_play'])->name('media.recordings.play');
});

Route::middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page', $watch])->name('admin.')->group(function (): void {
    Route::prefix('admin/recordings/{recording}')->whereUuid('recording')->name('recordings.')->group(function (): void {
        Route::post('open', [StaffRecordingController::class, 'open'])->middleware('throttle:video_play')->name('open');
        Route::post('close', [StaffRecordingController::class, 'close'])->middleware('throttle:api')->name('close');
    });
    Route::get('admin/media/recordings/{file}', [StaffRecordingController::class, 'piece'])->whereUuid('file')
        ->middleware([SignedPlayAddress::class, 'throttle:video_play'])->name('media.recordings.play');
});
