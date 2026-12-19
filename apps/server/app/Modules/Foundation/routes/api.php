<?php

declare(strict_types=1);

use App\Modules\Foundation\Http\Controllers\Api\AdminUserController;
use App\Modules\Foundation\Http\Controllers\Api\MeSecurityController;
use App\Modules\Foundation\Http\Controllers\Api\MyPermissionsController;
use App\Modules\Foundation\Http\Controllers\Api\SignInController;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

// Foundation API routes (plan-WP-07): loaded by the FoundationServiceProvider under /api/v1 in the api group (bearer tokens only, R8).
// One owner per file; each group adds its routes in its own block.

$anyApp = CheckForAnyAbility::class.':app:patient,app:doctor';
$doctorApp = CheckAbilities::class.':app:doctor';

// Group D (perms): spec/05 M01 GET /me/permissions (ANY signed-in app user); token-fresh added by group C (decision 28, R2).
Route::get('me/permissions', MyPermissionsController::class)
    ->middleware(['auth:sanctum', 'token-fresh', $anyApp, 'consent-current', 'can:'.PermissionKeys::MENUS_READ_OWN, 'throttle:api'])
    ->name('api.me.permissions');

// Group C (flows): the app sign-in (spec/05 M01, M02; decisions 26, 28, R1, R7, R8). Public; the ticket rides in the body.
Route::prefix('auth')->name('api.auth.')->group(function (): void {
    Route::post('otp/request', [SignInController::class, 'requestCode'])->middleware('throttle:otp_send')->name('otp.request');
    Route::post('otp/verify', [SignInController::class, 'verifyCode'])->middleware('throttle:otp_verify')->name('otp.verify');
    Route::post('staff/otp/verify', [SignInController::class, 'verifyStaffCode'])->middleware('throttle:otp_verify')->name('staff.otp.verify');
    Route::post('pin/verify', [SignInController::class, 'verifyPin'])->middleware('throttle:pin_verify')->name('pin.verify');
    Route::post('two-factor/challenge', [SignInController::class, 'challenge'])->middleware('throttle:second_step')->name('two-factor.challenge');
    Route::post('pin/reset', [SignInController::class, 'resetPin'])->middleware('throttle:second_step')->name('pin.reset');
    Route::post('gates/set-pin', [SignInController::class, 'setPinGate'])->middleware('throttle:second_step')->name('gates.set-pin');
    Route::post('logout', [SignInController::class, 'logout'])->middleware(['auth:sanctum', 'throttle:api'])->name('logout');
});

// Group C (flows): the app's own security (every /me route: auth:sanctum + token-fresh + ability + permission).
// Decision 33, B-N3: the re-consent gate (`consent-current`, 403 `consent_required` for a patient who has not accepted
// a new required text) is deny by default on every signed-in API route. Open on purpose: the PIN check (step-up),
// the device list and logout. ConsentGateRoutesTest walks the real route list and holds that list.
Route::prefix('me')->middleware(['auth:sanctum', 'token-fresh', $anyApp])->name('api.me.')->group(function () use ($doctorApp): void {
    Route::middleware(['consent-current', 'can:'.PermissionKeys::SECURITY_MANAGE_OWN])->group(function () use ($doctorApp): void {
        Route::get('two-factor', [MeSecurityController::class, 'twoFactor'])->middleware('throttle:api')->name('two-factor');
        Route::post('two-factor/enable', [MeSecurityController::class, 'enable'])->middleware('throttle:second_step')->name('two-factor.enable');
        Route::post('two-factor/confirm', [MeSecurityController::class, 'confirm'])->middleware([$doctorApp, 'step_up', 'throttle:two_factor'])->name('two-factor.confirm');
        Route::post('two-factor/disable', [MeSecurityController::class, 'disable'])->middleware(['step_up', 'throttle:second_step'])->name('two-factor.disable');
        Route::post('two-factor/recovery-codes', [MeSecurityController::class, 'recoveryCodes'])->middleware([$doctorApp, 'step_up', 'throttle:two_factor'])->name('two-factor.recovery-codes');
        Route::put('pin', [MeSecurityController::class, 'changePin'])->middleware('throttle:second_step')->name('pin');
    });
    // No consent gate (B-N3): the PIN check itself opens no data and is needed to sign a stolen device out.
    Route::post('step-up', [MeSecurityController::class, 'stepUp'])->middleware(['can:'.PermissionKeys::SECURITY_MANAGE_OWN, 'throttle:second_step'])->name('step-up');
    // No consent gate (B-N3): seeing and signing out devices is always allowed.
    Route::middleware(['can:'.PermissionKeys::DEVICES_MANAGE_OWN, 'throttle:api'])->group(function (): void {
        Route::get('devices', [MeSecurityController::class, 'devices'])->name('devices');
        Route::delete('devices/{device}', [MeSecurityController::class, 'revokeDevice'])->whereUuid('device')->name('devices.revoke');
    });
});

// Group C (flows): account lock (decision 30, R16): OPS (patient side, partners) or ADM, never oneself.
Route::post('admin/users/{user}/lock', [AdminUserController::class, 'lock'])
    ->whereUuid('user')
    ->middleware(['auth:sanctum', 'token-fresh', 'consent-current', 'can:'.PermissionKeys::USERS_LOCK, 'throttle:api'])
    ->name('api.admin.users.lock');
