<?php

declare(strict_types=1);

use App\Modules\Support\Http\Controllers\Api\NoticesController;
use App\Modules\Support\Support\SupportPermissions;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

// WP-15a below `api/v1` (spec/05 M09): the own notices. The admin side is web only, and no door is open for an SMS service
// (`/webhooks/sms/*`) before there is one.
Route::prefix('me/notifications')->middleware(['auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient,app:doctor', 'consent-current', 'auth-page', 'can:'.SupportPermissions::NOTICES, 'throttle:api'])
    ->name('api.me.notifications.')->group(function (): void {
        Route::get('/', [NoticesController::class, 'index'])->name('index');
        Route::post('read', [NoticesController::class, 'read'])->name('read');
    });
