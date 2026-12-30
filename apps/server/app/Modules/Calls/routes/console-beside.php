<?php

declare(strict_types=1);

use App\Modules\Calls\Http\Controllers\MessagesController;
use App\Modules\Calls\Http\Controllers\NumbersController;
use App\Modules\Calls\Http\Controllers\PapersController;
use App\Modules\Calls\Support\CallPermissions;
use Illuminate\Support\Facades\Route;

// What stands beside a call, for its doctor (plan-WP-16, routes). Whoever reads leaves a line in the access log (CallReads).
Route::prefix('console/consults/{consult}/call')->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page'])
    ->name('console.consults.call.')->whereUuid('consult')->group(function (): void {
        Route::post('numbers', NumbersController::class)->middleware(['can:'.CallPermissions::JOIN, 'throttle:call_numbers'])->name('numbers');
        Route::middleware('can:'.CallPermissions::CHAT)->group(function (): void {
            Route::get('messages', [MessagesController::class, 'index'])->middleware('throttle:api')->name('messages.index');
            Route::post('messages', [MessagesController::class, 'store'])->middleware('throttle:call_write')->name('messages.store');
            Route::get('papers', [PapersController::class, 'index'])->middleware('throttle:api')->name('papers.index');
            Route::post('papers', [PapersController::class, 'store'])->middleware('throttle:upload')->name('papers.store');
        });
    });

Route::get('console/calls/papers/{file}', [PapersController::class, 'file'])->whereUuid('file')
    ->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page', 'can:'.CallPermissions::CHAT, 'throttle:api'])->name('console.calls.papers.file');
