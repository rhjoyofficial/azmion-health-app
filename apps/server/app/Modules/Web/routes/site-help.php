<?php

declare(strict_types=1);

// Help on the website (plan-WP-15 decisions 32 and 33): writing to us without a login, and who to call in danger.

use App\Core\Http\SiteRequest;
use App\Modules\Web\Http\Controllers\ContactController;
use App\Modules\Web\Http\Controllers\EmergencyController;
use App\Modules\Web\Http\Middleware\KeptForAnHour;
use App\Modules\Web\Http\Middleware\SaysOnlyEnough;
use Illuminate\Support\Facades\Route;

Route::prefix('{locale}')->where(['locale' => 'bn|en'])->group(function (): void {
    Route::middleware(SiteRequest::PAGES)->group(function (): void {
        Route::get('contact', [ContactController::class, 'show'])->name('site.contact');
        // JSON, so what was typed stays on the page whatever we answer. No session and no login: the form brings a token of its own.
        Route::post('contact', [ContactController::class, 'store'])->middleware([SaysOnlyEnough::class, 'throttle:contact'])->name('site.contact.store');
    });

    // Outside the group: it has the last word about how long the page may be kept.
    Route::get('emergency', EmergencyController::class)->middleware([KeptForAnHour::class, SiteRequest::PAGES])->name('site.emergency');
});
