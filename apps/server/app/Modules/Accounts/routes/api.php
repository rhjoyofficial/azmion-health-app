<?php

declare(strict_types=1);

use App\Modules\Accounts\Http\Controllers\Api\ConsentTextsController;
use App\Modules\Accounts\Http\Controllers\Api\GateConsentController;
use App\Modules\Accounts\Http\Controllers\Api\PhoneMoveController;
use App\Modules\Accounts\Http\Controllers\Api\RegisterController;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

// Accounts API routes (plan-WP-07): loaded by the AccountsServiceProvider under /api/v1 in the api group (bearer tokens only, R8).
// One owner per file; each group adds its routes in its own block.

// Group C (flows): sign-up and the re-consent gate of the patient app (decisions 33, 36). Public; the ticket rides in the body.
Route::post('auth/register', RegisterController::class)->middleware('throttle:second_step')->name('api.auth.register');
Route::post('auth/gates/consent', GateConsentController::class)->middleware('throttle:second_step')->name('api.auth.gates.consent');
Route::get('consent-texts/current', ConsentTextsController::class)->middleware('throttle:public')->name('api.consent-texts.current');

// Group C (flows): the phone move (decision 38): STEP on start; the app keeps the ticket. Behind the re-consent gate (B-N3).
Route::prefix('me/phone-change')->middleware(['auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient,app:doctor', 'consent-current', 'can:'.PermissionKeys::SECURITY_MANAGE_OWN])
    ->name('api.me.phone-change')->group(function (): void {
        Route::post('/', [PhoneMoveController::class, 'start'])->middleware(['step_up', 'throttle:otp_send']);
        Route::post('{change}/confirm', [PhoneMoveController::class, 'confirm'])->whereUuid('change')->middleware('throttle:otp_verify')->name('.confirm');
    });
