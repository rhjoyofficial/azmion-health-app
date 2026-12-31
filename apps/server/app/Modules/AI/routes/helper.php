<?php

declare(strict_types=1);

use App\Modules\AI\Http\Controllers\Helper\HelperPageController;
use App\Modules\AI\Http\Controllers\Helper\TalkController;
use App\Modules\AI\Support\Helper\HelperPermissions;
use Illuminate\Support\Facades\Route;

// The helper of the patients (plan-WP-21, routes). Whose talk it is, is asked in each Action. The address of a line has only the wide limit
// of the site: `rate_limits.ai_helper` is counted in SendHelperMessage, after the words of a danger were read.
Route::prefix('app/helper')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page', 'can:'.HelperPermissions::USE, 'throttle:api'])
    ->name('app.helper.')->whereUuid('talk')->group(function (): void {
        Route::get('/', HelperPageController::class)->name('page');
        Route::post('talks', [TalkController::class, 'open'])->name('talks.open');
        Route::get('talks/{talk}', [TalkController::class, 'show'])->name('talks.show');
        Route::post('talks/{talk}/messages', [TalkController::class, 'send'])->name('talks.send');
        Route::post('talks/{talk}/send', [TalkController::class, 'toDoctor'])->middleware('can:'.HelperPermissions::SEND)->name('talks.to-doctor');
        Route::post('talks/{talk}/end', [TalkController::class, 'end'])->name('talks.end');
    });
