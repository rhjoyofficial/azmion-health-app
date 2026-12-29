<?php

declare(strict_types=1);

use App\Modules\Calls\Http\Controllers\MessagesController;
use App\Modules\Calls\Support\CallPermissions;
use Illuminate\Support\Facades\Route;

// What stands beside a call, for the patient's side and for guests (plan-WP-16, routes). The same two doors as in web-room.php, and
// MayEnter behind each address.
$beside = static function (): void {
    Route::middleware('can:'.CallPermissions::CHAT)->group(function (): void {
        Route::get('messages', [MessagesController::class, 'index'])->middleware('throttle:api')->name('messages.index');
        Route::post('messages', [MessagesController::class, 'store'])->middleware('throttle:call_write')->name('messages.store');
    });
};

Route::prefix('app')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page'])
    ->name('app.')->whereUuid(['person', 'consult'])->group(function () use ($beside): void {
        Route::prefix('people/{person}/consults/{consult}/call')->middleware('person:consults')->name('people.consults.call.')->group($beside);
        Route::prefix('calls/{consult}/call')->name('calls.')->group($beside);
    });
