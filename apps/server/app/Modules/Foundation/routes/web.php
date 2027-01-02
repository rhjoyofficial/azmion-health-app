<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Foundation\Actions\ReleaseRetentionRun;
use App\Modules\Foundation\Actions\ShowDeletions;
use App\Modules\Foundation\Actions\ShowSystem;
use App\Modules\Foundation\Fraud\FraudAccess;
use App\Modules\Foundation\Http\Controllers\Admin\DeletionsController;
use App\Modules\Foundation\Http\Controllers\Admin\FraudController;
use App\Modules\Foundation\Http\Controllers\Admin\RecordHistoryController;
use App\Modules\Foundation\Http\Controllers\Admin\RoleController;
use App\Modules\Foundation\Http\Controllers\Admin\StaffApprovalController;
use App\Modules\Foundation\Http\Controllers\Admin\StaffController;
use App\Modules\Foundation\Http\Controllers\Admin\StaffSecurityController;
use App\Modules\Foundation\Http\Controllers\Admin\SystemController;
use App\Modules\Foundation\Http\Controllers\Web\ActiveRoleController;
use App\Modules\Foundation\Http\Controllers\Web\ForgotPinController;
use App\Modules\Foundation\Http\Controllers\Web\GateController;
use App\Modules\Foundation\Http\Controllers\Web\HomeController;
use App\Modules\Foundation\Http\Controllers\Web\SecondStepController;
use App\Modules\Foundation\Http\Controllers\Web\SecurityController;
use App\Modules\Foundation\Http\Controllers\Web\SessionController;
use App\Modules\Foundation\Http\Controllers\Web\SignInController;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Models\StaffApproval;
use App\Modules\Foundation\Support\AccessGuard;
use App\Modules\Foundation\Support\OwnLogin;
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
            // `landing` before `can:` (plan-WP-11 decision 4): an account with no role yet has its own first page.
            ->middleware([...$consent, 'landing', 'can:'.PermissionKeys::MENUS_READ_OWN, 'throttle:api'])->name('home');

        // The page and the own PIN also open to an applicant, who has no role yet (OwnLogin); the rest of it needs the key.
        Route::middleware([...$consent, 'auth-page', 'can:'.OwnLogin::PIN])->group(function () use ($s): void {
            Route::get('settings/security', [SecurityController::class, 'show'])->middleware('throttle:api')->defaults('surface', $s)->name('settings.security');
            Route::put('settings/pin', [SecurityController::class, 'changePin'])->middleware('throttle:second_step')->defaults('surface', $s)->name('settings.pin');
        });

        Route::middleware([...$consent, 'auth-page', 'can:'.PermissionKeys::SECURITY_MANAGE_OWN])->group(function () use ($s): void {
            Route::post('settings/two-step/disable', [SecurityController::class, 'disableTwoStep'])->middleware(['step_up', 'throttle:second_step'])->defaults('surface', $s)->name('settings.two-step.disable');
            Route::post('settings/two-step/enable', [SecurityController::class, 'enableTwoStep'])->middleware('throttle:second_step')->defaults('surface', $s)->name('settings.two-step.enable');
            Route::post('settings/two-step/code', [SecurityController::class, 'enableTwoStepCode'])->middleware('throttle:otp_send')->defaults('surface', $s)->name('settings.two-step.code');
            if ($s !== 'app') {
                Route::post('settings/totp', [SecurityController::class, 'totpStart'])->middleware(['step_up', 'throttle:two_factor'])->defaults('surface', $s)->name('settings.totp');
                Route::post('settings/totp/confirm', [SecurityController::class, 'totpConfirm'])->middleware('throttle:two_factor')->defaults('surface', $s)->name('settings.totp.confirm');
                Route::post('settings/recovery-codes', [SecurityController::class, 'recoveryCodes'])->middleware(['step_up', 'throttle:two_factor'])->defaults('surface', $s)->name('settings.recovery-codes');
                Route::post('settings/second-step-method', [SecurityController::class, 'secondStepMethod'])->middleware('throttle:two_factor')->defaults('surface', $s)->name('settings.second-step-method');
            }
        });

        // No consent gate here, on purpose (B-N3): seeing and signing out devices is always allowed.
        Route::middleware(['auth-page', 'can:'.OwnLogin::DEVICES, 'throttle:api'])->group(function () use ($s): void {
            Route::get('settings/devices', [SecurityController::class, 'show'])->defaults('surface', $s)->name('settings.devices');
            Route::delete('settings/devices/{device}', [SecurityController::class, 'revokeDevice'])->whereUuid('device')->defaults('surface', $s)->name('settings.devices.revoke');
            Route::post('settings/devices/sign-out-others', [SecurityController::class, 'signOutOthers'])->defaults('surface', $s)->name('settings.devices.sign-out-others');
        });
    });
}

// WP-09 group B (access): AD-07 the role editor and AD-08 the staff pages (plan-WP-09 routes table, decisions 29 to 38,
// 54, 55). Signed in on the admin surface; every route names its permission (`can:`), every write the plan marks STEP
// carries `step_up`, every route `throttle:api`; the Actions check the permission, the reason and the step-up again.
// {adminRole} binds any role by id (the Role model's own binding is deny by default); {staffUser} binds staff and
// partner accounts only (never the system actor), so a patient or doctor id is 404 on every staff route (decision 38). The record history
// pages (decision 48, step 4) ask the key of the record's own page: foundation.roles.manage for a role and for a staff account.
Route::bind('adminRole', fn (string $value): Role => Role::query()->whereKey(strtolower($value))->firstOrFail());
Route::bind('staffUser', fn (string $value): User => AccessGuard::staffAccounts()->whereKey(strtolower($value))->firstOrFail());
// A request that waits for a second admin (WP-09 security review 19 Dec, FIX-1); the Actions decide who may act on it.
Route::bind('staffApproval', fn (string $value): StaffApproval => StaffApproval::query()->whereKey(strtolower($value))->firstOrFail());

Route::prefix('admin')
    ->middleware(['auth', 'device-session', 'surface:admin', 'idle'])
    ->name('admin.')
    ->whereUuid(['adminRole', 'staffUser', 'staffApproval'])
    ->group(function (): void {
        $manage = 'can:'.PermissionKeys::ROLES_MANAGE;

        Route::get('roles', [RoleController::class, 'index'])->middleware([$manage, 'throttle:api'])->defaults('surface', 'admin')->name('roles.index');
        Route::post('roles', [RoleController::class, 'store'])->middleware([$manage, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('roles.store');
        Route::get('roles/{adminRole}', [RoleController::class, 'show'])->middleware([$manage, 'throttle:api'])->defaults('surface', 'admin')->name('roles.show');
        Route::put('roles/{adminRole}/permissions', [RoleController::class, 'updatePermissions'])->middleware([$manage, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('roles.permissions');
        Route::delete('roles/{adminRole}', [RoleController::class, 'destroy'])->middleware([$manage, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('roles.destroy');
        Route::get('roles/{adminRole}/history', [RecordHistoryController::class, 'role'])->middleware([$manage, 'throttle:api'])->defaults('surface', 'admin')->name('roles.history');

        Route::get('staff', [StaffController::class, 'index'])->middleware(['can:'.PermissionKeys::USERS_LOCK, 'throttle:api'])->defaults('surface', 'admin')->name('staff.index');
        Route::post('staff', [StaffController::class, 'store'])->middleware([$manage, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('staff.store');
        Route::get('staff/{staffUser}', [StaffController::class, 'show'])->middleware([$manage, 'throttle:api'])->defaults('surface', 'admin')->name('staff.show');
        Route::get('staff/{staffUser}/history', [RecordHistoryController::class, 'staff'])->middleware([$manage, 'throttle:api'])->defaults('surface', 'admin')->name('staff.history');
        Route::patch('staff/{staffUser}', [StaffController::class, 'update'])->middleware([$manage, 'throttle:api'])->defaults('surface', 'admin')->name('staff.update');
        Route::put('staff/{staffUser}/bmdc', [StaffController::class, 'bmdc'])->middleware([$manage, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('staff.bmdc');
        Route::post('staff/{staffUser}/phone', [StaffController::class, 'phone'])->middleware([$manage, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('staff.phone');
        Route::put('staff/{staffUser}/roles', [StaffController::class, 'roles'])->middleware([$manage, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('staff.roles');
        Route::post('staff/{staffUser}/reopen-invite', [StaffController::class, 'reopenInvite'])->middleware([$manage, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('staff.reopen-invite');
        Route::post('staff/{staffUser}/lock', [StaffSecurityController::class, 'lock'])->middleware(['can:'.PermissionKeys::USERS_LOCK, 'throttle:api'])->defaults('surface', 'admin')->name('staff.lock');
        Route::post('staff/{staffUser}/unlock', [StaffSecurityController::class, 'unlock'])->middleware(['can:'.PermissionKeys::USERS_UNLOCK, 'throttle:api'])->defaults('surface', 'admin')->name('staff.unlock');
        Route::post('staff/{staffUser}/reset-second-step', [StaffSecurityController::class, 'resetSecondStep'])
            ->middleware(['can:'.PermissionKeys::SECOND_STEP_RESET, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('staff.reset-second-step');

        // WP-26 (AD-59): our services and the backups, and "I have seen it" of an alarm.
        Route::get('system', [SystemController::class, 'index'])->middleware(['can:'.ShowSystem::KEY, 'throttle:api'])->defaults('surface', 'admin')->name('system.index');
        Route::post('system/alarms/{alarm}/seen', [SystemController::class, 'seen'])->whereUuid('alarm')
            ->middleware(['can:'.ShowSystem::KEY, 'throttle:api'])->defaults('surface', 'admin')->name('system.seen');

        // WP-25 (AD-58): what the nightly deletion took, and the release of a run its brake stopped.
        Route::get('deletions', [DeletionsController::class, 'index'])->middleware(['can:'.ShowDeletions::KEY, 'throttle:api'])->defaults('surface', 'admin')->name('deletions.index');
        Route::post('deletions/runs/{run}/release', [DeletionsController::class, 'release'])->whereUuid('run')
            ->middleware(['can:'.ReleaseRetentionRun::KEY, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('deletions.release');

        // WP-25 (AD-24): the list of misuse. Finance sees two kinds and decides nothing (FraudAccess).
        Route::get('fraud', [FraudController::class, 'index'])->middleware(['can:'.FraudAccess::KEY, 'throttle:api'])->defaults('surface', 'admin')->name('fraud.index');
        Route::get('fraud/{signal}', [FraudController::class, 'show'])->whereUuid('signal')->middleware(['can:'.FraudAccess::KEY, 'throttle:api'])->defaults('surface', 'admin')->name('fraud.show');
        Route::post('fraud/{signal}/decide', [FraudController::class, 'decide'])->whereUuid('signal')->middleware(['can:'.FraudAccess::KEY, 'throttle:api'])->defaults('surface', 'admin')->name('fraud.decide');

        Route::get('staff-approvals', [StaffApprovalController::class, 'index'])->middleware([$manage, 'throttle:api'])->defaults('surface', 'admin')->name('staff-approvals.index');
        Route::post('staff-approvals/{staffApproval}/approve', [StaffApprovalController::class, 'approve'])->middleware([$manage, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('staff-approvals.approve');
        Route::post('staff-approvals/{staffApproval}/refuse', [StaffApprovalController::class, 'refuse'])->middleware([$manage, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('staff-approvals.refuse');
        Route::post('staff-approvals/{staffApproval}/cancel', [StaffApprovalController::class, 'cancel'])->middleware([$manage, 'throttle:api'])->defaults('surface', 'admin')->name('staff-approvals.cancel');
    });
