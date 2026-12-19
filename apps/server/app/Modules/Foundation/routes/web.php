<?php

declare(strict_types=1);

use App\Modules\Foundation\Http\Controllers\Web\ActiveRoleController;
use App\Modules\Foundation\Http\Controllers\Web\ForgotPinController;
use App\Modules\Foundation\Http\Controllers\Web\GateController;
use App\Modules\Foundation\Http\Controllers\Web\HomeController;
use App\Modules\Foundation\Http\Controllers\Web\SecondStepController;
use App\Modules\Foundation\Http\Controllers\Web\SecurityController;
use App\Modules\Foundation\Http\Controllers\Web\SessionController;
use App\Modules\Foundation\Http\Controllers\Web\SignInController;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\Route;

// Foundation web routes (plan-WP-07): loaded by the FoundationServiceProvider inside the web group (session, CSRF, SetLocale).
// One owner per file; each group adds its routes in its own block.

// Group D (perms): AD-03 role switch for a staff user holding several roles (decision 34), on the admin surface.
Route::middleware(['auth', 'device-session', 'surface:admin', 'idle', 'can:'.PermissionKeys::MENUS_READ_OWN, 'throttle:api'])->group(function (): void {
    Route::post('admin/active-role', ActiveRoleController::class)
        ->defaults('surface', 'admin')
        ->name('admin.active-role');
});

// Group C (flows): the sign-in of each web surface (route table; decisions 6, 7, 13 to 16, 21, 23, 24, R1, R7, R24).
// Guest routes: `guest-surface` (decision 24, R24) and `auth-page` (no-store, R20). Every URL a page posts to is a prop.
foreach (['app', 'console', 'admin'] as $s) {
    Route::prefix($s)->middleware(['guest-surface:'.$s, 'auth-page'])->name($s.'.')->group(function () use ($s): void {
        Route::get('sign-in', [SignInController::class, 'show'])->middleware('throttle:public')->defaults('surface', $s)->name('sign-in');
        Route::post('sign-in/code', [SignInController::class, 'sendCode'])->middleware('throttle:otp_send')->defaults('surface', $s)->name('sign-in.code');
        Route::post('sign-in/verify', [SignInController::class, 'verifyCode'])->middleware('throttle:otp_verify')->defaults('surface', $s)->name('sign-in.verify');
        Route::post('sign-in/change-number', [SignInController::class, 'restart'])->middleware('throttle:public')->defaults('surface', $s)->name('sign-in.change-number');
        Route::post('sign-in/choose-account', [SignInController::class, 'chooseAccount'])->middleware('throttle:otp_verify')->defaults('surface', $s)->name('sign-in.choose-account');
        Route::get('sign-in/second-step', [SecondStepController::class, 'show'])->middleware('throttle:public')->defaults('surface', $s)->name('sign-in.second-step');
        Route::post('sign-in/second-step', [SecondStepController::class, 'submit'])->middleware('throttle:second_step')->defaults('surface', $s)->name('sign-in.second-step.submit');
        if ($s !== 'app') {
            Route::get('sign-in/gates/set-pin', [GateController::class, 'showSetPin'])->middleware('throttle:public')->defaults('surface', $s)->name('sign-in.gates.set-pin');
            Route::post('sign-in/gates/set-pin', [GateController::class, 'submitSetPin'])->middleware('throttle:second_step')->defaults('surface', $s)->name('sign-in.gates.set-pin.submit');
            Route::get('sign-in/gates/enrol', [GateController::class, 'showEnrol'])->middleware('throttle:public')->defaults('surface', $s)->name('sign-in.gates.enrol');
            Route::post('sign-in/gates/enrol', [GateController::class, 'submitEnrol'])->middleware('throttle:two_factor')->defaults('surface', $s)->name('sign-in.gates.enrol.submit');
        }
    });
}

// Forgot PIN: the patient website only (R1; staff and doctors ask an admin).
Route::prefix('app/pin/forgot')->middleware(['guest-surface:app', 'auth-page'])->name('app.pin.forgot')->group(function (): void {
    Route::get('/', [ForgotPinController::class, 'show'])->middleware('throttle:public');
    Route::post('code', [ForgotPinController::class, 'sendCode'])->middleware('throttle:otp_send')->name('.code');
    Route::post('verify', [ForgotPinController::class, 'verify'])->middleware('throttle:otp_verify')->name('.verify');
    Route::post('pin', [ForgotPinController::class, 'setPin'])->middleware('throttle:second_step')->name('.pin');
});

// Self-service (decision 27, R20): a person without any role can still sign out and keep the session alive.
// These three stay open while a new consent text waits (B-N3; the list is in tests/Feature/Accounts/ConsentGateRoutesTest.php).
Route::post('sign-out', [SessionController::class, 'signOut'])->middleware('auth')->name('sign-out');
Route::post('session/keepalive', [SessionController::class, 'keepalive'])->middleware(['auth', 'device-session', 'idle', 'throttle:api'])->name('session.keepalive');
Route::post('step-up', [SessionController::class, 'stepUp'])
    ->middleware(['auth', 'device-session', 'idle', 'auth-page', 'can:'.PermissionKeys::SECURITY_MANAGE_OWN, 'throttle:second_step'])->name('step-up');

// Signed in on each surface: home and the own security page (decisions 13 to 18, 22, 25; WB-27, DC-30, staff page).
// Decision 33, B-N3: the re-consent gate is deny by default on the patient surface. Every signed-in /app route carries
// `consent-current` (after the sign-in checks, before the permission check) except the device list below, which must
// stay reachable to shut a stolen device out. ConsentGateRoutesTest walks the real route list and fails on a route
// without the gate that is not on its list.
foreach (['app', 'console', 'admin'] as $s) {
    $signedIn = ['auth', 'device-session', 'surface:'.$s, 'idle'];
    $consent = $s === 'app' ? ['consent-current'] : [];
    Route::prefix($s)->middleware($signedIn)->name($s.'.')->group(function () use ($s, $consent): void {
        Route::get('/', [HomeController::class, match ($s) {
            'app' => 'patient', 'console' => 'console', default => 'admin'
        }])
            ->middleware([...$consent, 'can:'.PermissionKeys::MENUS_READ_OWN, 'throttle:api'])->name('home');

        Route::middleware([...$consent, 'auth-page', 'can:'.PermissionKeys::SECURITY_MANAGE_OWN])->group(function () use ($s): void {
            Route::get('settings/security', [SecurityController::class, 'show'])->middleware('throttle:api')->defaults('surface', $s)->name('settings.security');
            Route::post('settings/two-step/disable', [SecurityController::class, 'disableTwoStep'])->middleware(['step_up', 'throttle:second_step'])->defaults('surface', $s)->name('settings.two-step.disable');
            Route::post('settings/two-step/enable', [SecurityController::class, 'enableTwoStep'])->middleware('throttle:second_step')->defaults('surface', $s)->name('settings.two-step.enable');
            Route::post('settings/two-step/code', [SecurityController::class, 'enableTwoStepCode'])->middleware('throttle:otp_send')->defaults('surface', $s)->name('settings.two-step.code');
            Route::put('settings/pin', [SecurityController::class, 'changePin'])->middleware('throttle:second_step')->defaults('surface', $s)->name('settings.pin');
            if ($s !== 'app') {
                Route::post('settings/totp', [SecurityController::class, 'totpStart'])->middleware(['step_up', 'throttle:two_factor'])->defaults('surface', $s)->name('settings.totp');
                Route::post('settings/totp/confirm', [SecurityController::class, 'totpConfirm'])->middleware('throttle:two_factor')->defaults('surface', $s)->name('settings.totp.confirm');
                Route::post('settings/recovery-codes', [SecurityController::class, 'recoveryCodes'])->middleware(['step_up', 'throttle:two_factor'])->defaults('surface', $s)->name('settings.recovery-codes');
                Route::post('settings/second-step-method', [SecurityController::class, 'secondStepMethod'])->middleware('throttle:two_factor')->defaults('surface', $s)->name('settings.second-step-method');
            }
        });

        // No consent gate here, on purpose (B-N3): seeing and signing out devices is always allowed.
        Route::middleware(['auth-page', 'can:'.PermissionKeys::DEVICES_MANAGE_OWN, 'throttle:api'])->group(function () use ($s): void {
            Route::get('settings/devices', [SecurityController::class, 'show'])->defaults('surface', $s)->name('settings.devices');
            Route::delete('settings/devices/{device}', [SecurityController::class, 'revokeDevice'])->whereUuid('device')->defaults('surface', $s)->name('settings.devices.revoke');
            Route::post('settings/devices/sign-out-others', [SecurityController::class, 'signOutOthers'])->defaults('surface', $s)->name('settings.devices.sign-out-others');
        });
    });
}
