<?php

declare(strict_types=1);

use App\Modules\Calls\Http\Controllers\MessagesController;
use App\Modules\Calls\Support\CallPermissions;
use Illuminate\Support\Facades\Route;

// What stands beside a call, for its doctor (plan-WP-16, routes). The page itself stands in the access log, before any of it is asked.
Route::prefix('console/consults/{consult}/call')->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page'])
    ->name('console.consults.call.')->whereUuid('consult')->group(function (): void {
        Route::middleware('can:'.CallPermissions::CHAT)->group(function (): void {
            Route::get('messages', [MessagesController::class, 'index'])->middleware('throttle:api')->name('messages.index');
            Route::post('messages', [MessagesController::class, 'store'])->middleware('throttle:call_write')->name('messages.store');
        });
    });
