<?php

declare(strict_types=1);

use App\Modules\Doctors\Http\Controllers\Admin\DutyRolesController;
use App\Modules\Doctors\Http\Controllers\Admin\RosterController;
use App\Modules\Doctors\Http\Controllers\Console\ShiftController;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\Route;

// Group E1, the duty roster, the own shifts and the duty switch (decisions 40 to 44, 57), on both surfaces.
// Every admin route here: ['auth', 'device-session', 'surface:admin', 'idle', 'can:<key>', 'throttle:api'], below 'admin'.
// `auth-page`: names, hours and duties of doctors are kept by no browser and no proxy (no-store, R9).
// {shift} and {member} bind only what the reader may see (404 otherwise); the Policy is asked again inside the Actions.
$roster = 'can:'.PermissionKeys::DOCTOR_ROSTER_MANAGE;

Route::prefix('console')->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page'])->name('console.')->whereUuid(['shift', 'member'])
    ->group(function () use ($roster): void {
        Route::get('shifts', [ShiftController::class, 'index'])->middleware(['can:viewOwn,'.DutyShift::class, 'throttle:api'])->defaults('surface', 'console')->name('shifts');
        Route::post('duty/status', [ShiftController::class, 'status'])->middleware(['can:'.PermissionKeys::DUTY_STATUS_SET_OWN, 'throttle:api'])->defaults('surface', 'console')->name('duty.status');
        Route::post('shifts/{shift}/members', [ShiftController::class, 'addMember'])->middleware([$roster, 'throttle:api'])->defaults('surface', 'console')->name('shifts.members.store');
        Route::delete('shifts/{shift}/members/{member}', [ShiftController::class, 'removeMember'])->middleware([$roster, 'throttle:api'])->defaults('surface', 'console')->name('shifts.members.destroy');
    });

Route::prefix('admin')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page'])->name('admin.')->whereUuid(['shift', 'member', 'doctor'])
    ->group(function () use ($roster): void {
        Route::get('roster', [RosterController::class, 'index'])->middleware([$roster, 'throttle:api'])->defaults('surface', 'admin')->name('roster');
        Route::post('roster/copy-week', [RosterController::class, 'copyWeek'])->middleware([$roster, 'throttle:api'])->defaults('surface', 'admin')->name('roster.copy-week');
        Route::post('roster/shifts', [RosterController::class, 'store'])->middleware([$roster, 'throttle:api'])->defaults('surface', 'admin')->name('roster.shifts.store');
        Route::patch('roster/shifts/{shift}', [RosterController::class, 'update'])->middleware([$roster, 'throttle:api'])->defaults('surface', 'admin')->name('roster.shifts.update');
        Route::delete('roster/shifts/{shift}', [RosterController::class, 'destroy'])->middleware([$roster, 'throttle:api'])->defaults('surface', 'admin')->name('roster.shifts.destroy');
        Route::post('roster/shifts/{shift}/publish', [RosterController::class, 'publish'])->middleware([$roster, 'throttle:api'])->defaults('surface', 'admin')->name('roster.shifts.publish');
        Route::post('roster/shifts/{shift}/cancel', [RosterController::class, 'cancel'])->middleware([$roster, 'throttle:api'])->defaults('surface', 'admin')->name('roster.shifts.cancel');
        Route::post('roster/shifts/{shift}/members', [RosterController::class, 'addMember'])->middleware([$roster, 'throttle:api'])->defaults('surface', 'admin')->name('roster.shifts.members.store');
        Route::delete('roster/shifts/{shift}/members/{member}', [RosterController::class, 'removeMember'])->middleware([$roster, 'throttle:api'])->defaults('surface', 'admin')->name('roster.shifts.members.destroy');
        Route::put('doctors/{doctor}/duty-roles', [DutyRolesController::class, 'update'])
            ->middleware(['can:'.PermissionKeys::ROLES_MANAGE, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('doctors.duty-roles');
    });
