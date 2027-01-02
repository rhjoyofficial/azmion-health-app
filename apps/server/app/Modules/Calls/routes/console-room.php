<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Calls\Http\Controllers\CallPageController;
use App\Modules\Calls\Http\Controllers\Console\DoctorCallController;
use App\Modules\Calls\Http\Controllers\RoomController;
use App\Modules\Calls\Http\Middleware\CallPageHeaders;
use App\Modules\Calls\Support\CallPermissions;
use Illuminate\Support\Facades\Route;

// The room of a call for its doctor (plan-WP-16, routes). Which doctor is asked behind each address (MayEnter): the one of this consult,
// approved and in date.
Route::prefix('console/consults/{consult}/call')->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page', 'can:'.CallPermissions::JOIN])
    ->name('console.consults.call.')->whereUuid('consult')->group(function (): void {
        Route::get('/', [CallPageController::class, 'doctor'])->middleware(['throttle:api', CallPageHeaders::class])->name('show');
        Route::get('state', [RoomController::class, 'state'])->middleware('throttle:api')->name('state');
        Route::post('token', [RoomController::class, 'token'])->middleware('throttle:call_token')->name('token');
        Route::middleware('throttle:call_write')->group(function (): void {
            Route::post('tried', [RoomController::class, 'tried'])->name('tried');
            Route::post('published', [RoomController::class, 'published'])->name('published');
            Route::post('leave', [RoomController::class, 'leave'])->name('leave');
            Route::post('start', [DoctorCallController::class, 'start'])->name('start');
            Route::post('without-recording', [DoctorCallController::class, 'withoutRecording'])->name('without-recording');
            Route::post('spoken-consent', [DoctorCallController::class, 'spokenConsent'])->middleware(['can:'.CallPermissions::SPOKEN_CONSENT, Idempotency::class])->name('spoken-consent');
            Route::post('consent/take-back', [RoomController::class, 'takeConsentBack'])->name('consent.take-back');
            Route::post('ring', [DoctorCallController::class, 'ring'])->name('ring');
            Route::post('end', [DoctorCallController::class, 'end'])->middleware('can:'.CallPermissions::END)->name('end');
            Route::post('call-again', [DoctorCallController::class, 'callAgain'])->name('call-again');
            Route::put('checklist', [DoctorCallController::class, 'checklist'])->middleware('can:'.CallPermissions::CHECKLIST)->name('checklist');
            Route::post('enough', [DoctorCallController::class, 'enough'])->middleware(['can:'.CallPermissions::CHECKLIST, Idempotency::class])->name('enough');
        });
    });
