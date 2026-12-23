<?php

declare(strict_types=1);

use App\Modules\Doctors\Http\Controllers\Schedule\AdminScheduleController;
use App\Modules\Doctors\Http\Controllers\Schedule\ScheduleController;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\Route;

// Group D, the weekly plan and its exceptions (plan-WP-11 decisions 32 to 39), on both surfaces.

// DC-17: the calendar of the doctor who is signed in. `auth-page` keeps the page and the preview out of every store (R9).
Route::prefix('console/schedule')
    ->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page', 'can:'.PermissionKeys::DOCTOR_SCHEDULE_EDIT_OWN, 'throttle:api'])
    ->name('console.schedule')
    ->whereUuid('exception')
    ->group(function (): void {
        Route::get('/', [ScheduleController::class, 'index'])->defaults('surface', 'console');
        Route::post('preview', [ScheduleController::class, 'preview'])->defaults('surface', 'console')->name('.preview');
        Route::put('/', [ScheduleController::class, 'update'])->defaults('surface', 'console')->name('.save');
        Route::post('exceptions', [ScheduleController::class, 'addException'])->defaults('surface', 'console')->name('.exceptions.add');
        Route::delete('exceptions/{exception}', [ScheduleController::class, 'removeException'])->middleware('can:remove,exception')
            ->defaults('surface', 'console')->name('.exceptions.remove');
    });

// AD-12, tab `schedule`: who may open the tab may change it, and for everybody else the doctor is not there (decision 39).
Route::prefix('admin/doctors/{doctor}/schedule')
    ->middleware(['auth', 'device-session', 'surface:admin', 'idle', "can:viewTab,doctor,'schedule'", 'throttle:api'])
    ->name('admin.doctors.schedule')
    ->whereUuid(['doctor', 'exception'])
    ->group(function (): void {
        Route::put('/', [AdminScheduleController::class, 'update'])->defaults('surface', 'admin')->name('.save');
        Route::post('exceptions', [AdminScheduleController::class, 'addException'])->defaults('surface', 'admin')->name('.exceptions.add');
        Route::delete('exceptions/{exception}', [AdminScheduleController::class, 'removeException'])->middleware('can:remove,exception')
            ->defaults('surface', 'admin')->name('.exceptions.remove');
    });
