<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Support\Http\Controllers\SupportController;
use App\Modules\Support\Support\SupportPermissions;
use Illuminate\Support\Facades\Route;

// WP-15b, writing to us (decisions 21 to 23): the page of the login itself, so no address names a conversation.
foreach (['app' => ['consent-current'], 'console' => []] as $surface => $more) {
    Route::prefix($surface)->middleware(['auth', 'device-session', "surface:{$surface}", 'idle', ...$more, 'auth-page', 'can:'.SupportPermissions::CHAT_USE])
        ->name("{$surface}.support.")->group(function (): void {
            Route::get('support', [SupportController::class, 'index'])->middleware('throttle:api')->name('index');
            Route::post('support/messages', [SupportController::class, 'write'])->middleware(['throttle:support_write', Idempotency::class])->name('write');
            Route::post('support/call-backs', [SupportController::class, 'callBack'])->middleware(['throttle:support_write', Idempotency::class])->name('call-back');
        });
}
