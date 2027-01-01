<?php

declare(strict_types=1);

use App\Modules\Booking\Http\Middleware\InOpenSession;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Calls\Http\Controllers\CallPageController;
use App\Modules\Calls\Http\Controllers\NumbersController;
use App\Modules\Calls\Http\Controllers\RoomController;
use App\Modules\Calls\Http\Middleware\CallPageHeaders;
use App\Modules\Calls\Support\CallPermissions;
use Illuminate\Support\Facades\Route;

// The call with the patient beside a health worker (plan-WP-24 decision 27): what the call itself needs, inside an open session. No lines, no
// papers, no guests, no bell. InOpenSession asks for the session of the address, MayEnter for the right to come in.
Route::prefix('hw/sessions/{session}/consults/{consult}/call')
    ->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page', 'can:'.BookingPermissions::HELP_LOOK_UP, 'can:'.CallPermissions::JOIN, InOpenSession::class])
    ->name('hw.sessions.call.')->whereUuid(['session', 'consult'])->group(function (): void {
        Route::get('/', [CallPageController::class, 'helper'])->middleware(['throttle:api', CallPageHeaders::class])->defaults('surface', 'admin')->name('show');
        Route::get('state', [RoomController::class, 'state'])->middleware('throttle:api')->defaults('surface', 'admin')->name('state');
        Route::post('token', [RoomController::class, 'token'])->middleware('throttle:call_token')->defaults('surface', 'admin')->name('token');
        Route::post('tried', [RoomController::class, 'tried'])->middleware('throttle:call_write')->defaults('surface', 'admin')->name('tried');
        Route::post('published', [RoomController::class, 'published'])->middleware('throttle:call_write')->defaults('surface', 'admin')->name('published');
        Route::post('leave', [RoomController::class, 'leave'])->middleware('throttle:call_write')->defaults('surface', 'admin')->name('leave');
        Route::post('numbers', NumbersController::class)->middleware('throttle:call_numbers')->defaults('surface', 'admin')->name('numbers');
    });
