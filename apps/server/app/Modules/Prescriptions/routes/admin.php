<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Prescriptions\Http\Controllers\Admin\ContentsController;
use App\Modules\Prescriptions\Http\Controllers\Admin\OfficePrescriptionController;
use App\Modules\Prescriptions\Support\RxPermissions;
use Illuminate\Support\Facades\Route;

// WP-17a: what the office does for a doctor who cannot (plan-WP-17 decisions 24 and 26), with a fresh second step.
Route::prefix('admin')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page', 'step_up', 'throttle:rx_write', Idempotency::class])->name('admin.')
    ->whereUuid(['consult', 'prescription'])->group(function (): void {
        Route::post('consults/{consult}/close-for-doctor', [OfficePrescriptionController::class, 'closeForDoctor'])
            ->middleware('can:'.RxPermissions::CLOSE_FOR_DOCTOR)->defaults('surface', 'admin')->name('consults.close-for-doctor');
        Route::post('prescriptions/{prescription}/cancel', [OfficePrescriptionController::class, 'cancel'])
            ->middleware('can:'.RxPermissions::CANCEL)->defaults('surface', 'admin')->name('prescriptions.cancel');
    });

// A signed prescription, read with a written reason (plan-WP-17 decision 20).
Route::prefix('admin/prescriptions')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page', 'can:'.RxPermissions::READ, 'throttle:api'])->name('admin.prescriptions.')
    ->whereUuid('prescription')->group(function (): void {
        Route::get('{prescription}', [OfficePrescriptionController::class, 'show'])->defaults('surface', 'admin')->name('show');
        Route::post('{prescription}/read', [OfficePrescriptionController::class, 'read'])->defaults('surface', 'admin')->name('read');
        Route::post('{prescription}/private-warnings', [OfficePrescriptionController::class, 'privateWarnings'])->defaults('surface', 'admin')->name('private-warnings');
    });

// The contents of medicines (plan-WP-17 decision 10). Both writers repeat themselves without harm: a second "forbid" finds it forbidden, a
// second question finds the first one, a second answer hears that it is answered.
Route::prefix('admin')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page', 'can:'.RxPermissions::CONTENTS, 'throttle:api'])->name('admin.')
    ->whereUuid(['ingredient', 'question'])->group(function (): void {
        Route::get('contents', [ContentsController::class, 'index'])->defaults('surface', 'admin')->name('contents.index');
        Route::post('contents/{ingredient}/forbid', [ContentsController::class, 'forbid'])->defaults('surface', 'admin')->name('contents.forbid');
        Route::post('content-questions', [ContentsController::class, 'ask'])->middleware('step_up')->defaults('surface', 'admin')->name('content-questions.ask');
        Route::post('content-questions/{question}/answer', [ContentsController::class, 'answer'])->middleware('step_up')->defaults('surface', 'admin')->name('content-questions.answer');
    });
