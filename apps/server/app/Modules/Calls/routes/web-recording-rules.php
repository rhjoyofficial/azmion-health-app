<?php

declare(strict_types=1);

use App\Modules\Calls\Http\Controllers\Admin\RecordingRuleController;
use App\Modules\Calls\Support\CallPermissions;
use Illuminate\Support\Facades\Route;

// How calls are recorded (CR-10, plan-WP-16 decision 37). Both writes ask for the PIN again.
Route::prefix('admin/recording-rules')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'can:'.CallPermissions::RULES, 'throttle:api'])
    ->name('admin.recording-rules.')->group(function (): void {
        Route::get('/', [RecordingRuleController::class, 'index'])->name('index');
        Route::post('/', [RecordingRuleController::class, 'store'])->middleware('step_up')->name('store');
        Route::delete('{rule}', [RecordingRuleController::class, 'destroy'])->whereUuid('rule')->middleware('step_up')->name('destroy');
    });
