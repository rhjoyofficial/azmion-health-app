<?php

declare(strict_types=1);

use App\Modules\Calls\Http\Controllers\CallCodeController;
use App\Modules\Calls\Http\Controllers\InvitationsController;
use App\Modules\Calls\Http\Controllers\MessagesController;
use App\Modules\Calls\Http\Controllers\NumbersController;
use App\Modules\Calls\Http\Controllers\PapersController;
use App\Modules\Calls\Support\CallPermissions;
use Illuminate\Support\Facades\Route;

// What stands beside a call, for the patient's side and for guests (plan-WP-16, routes). The same two doors as in web-room.php, and
// MayEnter behind each address.
$beside = static function (): void {
    Route::post('numbers', NumbersController::class)->middleware(['can:'.CallPermissions::JOIN, 'throttle:call_numbers'])->name('numbers');
    Route::middleware('can:'.CallPermissions::CHAT)->group(function (): void {
        Route::get('messages', [MessagesController::class, 'index'])->middleware('throttle:api')->name('messages.index');
        Route::post('messages', [MessagesController::class, 'store'])->middleware('throttle:call_write')->name('messages.store');
        Route::get('papers', [PapersController::class, 'index'])->middleware('throttle:api')->name('papers.index');
        Route::post('papers', [PapersController::class, 'store'])->middleware('throttle:upload')->name('papers.store');
    });
};

Route::prefix('app')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page'])
    ->name('app.')->whereUuid(['person', 'consult', 'invitation'])->group(function () use ($beside): void {
        Route::prefix('people/{person}/consults/{consult}/call')->middleware('person:consults')->name('people.consults.call.')->group(function () use ($beside): void {
            $beside();
            Route::middleware('can:'.CallPermissions::INVITE)->group(function (): void {
                Route::get('invitations', [InvitationsController::class, 'index'])->middleware('throttle:api')->name('invitations.index');
                Route::post('invitations', [InvitationsController::class, 'store'])->middleware('throttle:call_write')->name('invitations.store');
                Route::delete('invitations/{invitation}', [InvitationsController::class, 'destroy'])->middleware('throttle:call_write')->name('invitations.destroy');
            });
        });
        Route::prefix('calls/{consult}/call')->name('calls.')->group($beside);
        // Whoever was invited types the code here. The page names no consult, and a wrong code learns nothing.
        Route::middleware('can:'.CallPermissions::JOIN)->group(function (): void {
            Route::get('calls/code', [CallCodeController::class, 'show'])->middleware('throttle:api')->name('calls.code.show');
            Route::post('calls/code', [CallCodeController::class, 'store'])->middleware('throttle:call_code')->name('calls.code.store');
        });
        // A signed address for one login; it holds the paper alone, and the consult is asked from it again.
        Route::get('calls/papers/{file}', [PapersController::class, 'file'])->whereUuid('file')->middleware(['can:'.CallPermissions::CHAT, 'throttle:api'])->name('calls.papers.file');
    });
