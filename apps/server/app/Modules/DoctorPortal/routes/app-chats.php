<?php

declare(strict_types=1);

use App\Modules\DoctorPortal\Http\Controllers\OwnChatController;
use App\Modules\DoctorPortal\Support\WorkPermissions;
use Illuminate\Support\Facades\Route;

// The answer of a doctor on duty, for the side of the person (plan-WP-21, routes): who may send a talk may read it. Whose case it is, is asked in ReadOwnChat; every no is a 404.
Route::prefix('app')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page', 'can:'.WorkPermissions::OWN_CHAT, 'throttle:api'])
    ->name('app.')->whereUuid('chat')->group(function (): void {
        Route::get('doctor-chats/{chat}', OwnChatController::class)->name('doctor-chats.show');
    });
