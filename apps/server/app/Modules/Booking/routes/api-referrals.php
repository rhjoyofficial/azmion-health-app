<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Booking\Http\Controllers\Api\ReferralsController;
use App\Modules\Booking\Support\BookingPermissions;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

// WP-12c below `api/v1` (spec/05 M04). The app of a doctor proposes, the app of a patient answers; both only send, and read on the website.
Route::prefix('referrals')->name('api.referrals.')->whereUuid('referral')->group(function (): void {
    Route::post('/', [ReferralsController::class, 'store'])
        ->middleware(['auth:sanctum', 'token-fresh', CheckAbilities::class.':app:doctor', 'consent-current', 'auth-page', 'can:'.BookingPermissions::REFERRAL_CREATE, 'throttle:api', Idempotency::class])->name('store');
    Route::post('{referral}/consent', [ReferralsController::class, 'consent'])
        ->middleware(['auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient', 'consent-current', 'auth-page', 'can:'.BookingPermissions::REFERRAL_CONSENT, 'throttle:api', Idempotency::class])->name('consent');
});
