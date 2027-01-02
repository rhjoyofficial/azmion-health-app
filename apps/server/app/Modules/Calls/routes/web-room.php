<?php

declare(strict_types=1);

use App\Modules\Calls\Http\Controllers\CallPageController;
use App\Modules\Calls\Http\Controllers\RoomController;
use App\Modules\Calls\Http\Middleware\CallPageHeaders;
use App\Modules\Calls\Support\CallPermissions;
use Illuminate\Support\Facades\Route;

// The room of a call for the patient's side and for guests (plan-WP-16, routes). `person:consults` stands before every address with a
// person in it; MayEnter decides again behind each of them. A guest has no person here, so a guest's address names only the consult.
$room = static function (): void {
    Route::get('/', [CallPageController::class, 'patient'])->middleware(['throttle:api', CallPageHeaders::class])->name('show');
    Route::get('state', [RoomController::class, 'state'])->middleware('throttle:api')->name('state');
    Route::post('token', [RoomController::class, 'token'])->middleware('throttle:call_token')->name('token');
    Route::post('tried', [RoomController::class, 'tried'])->middleware('throttle:call_write')->name('tried');
    Route::post('published', [RoomController::class, 'published'])->middleware('throttle:call_write')->name('published');
    Route::post('leave', [RoomController::class, 'leave'])->middleware('throttle:call_write')->name('leave');
};

Route::prefix('app')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page', 'can:'.CallPermissions::JOIN])
    ->name('app.')->whereUuid(['person', 'consult'])->group(function () use ($room): void {
        Route::prefix('people/{person}/consults/{consult}/call')->middleware('person:consults')->name('people.consults.call.')->group(function () use ($room): void {
            $room();
            Route::post('consent/take-back', [RoomController::class, 'takeConsentBack'])->middleware('throttle:call_write')->name('consent.take-back');
            Route::post('ring/answer', [RoomController::class, 'answerRing'])->middleware('throttle:call_write')->name('ring.answer');
            Route::post('ring/decline', [RoomController::class, 'declineRing'])->middleware('throttle:call_write')->name('ring.decline');
        });
        Route::prefix('calls/{consult}/call')->name('calls.')->group($room);
    });
