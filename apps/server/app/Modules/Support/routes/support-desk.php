<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Support\Http\Controllers\Admin\AlarmPhoneController;
use App\Modules\Support\Http\Controllers\Admin\ContactDeskController;
use App\Modules\Support\Http\Controllers\Admin\SupportInboxController;
use App\Modules\Support\Http\Controllers\Admin\SupportTaskController;
use App\Modules\Support\Support\SupportPermissions;
use Illuminate\Support\Facades\Route;

// WP-15b, the desk of support (AD-17, AD-18): operations and admins. An id that does not exist is 404 after the right was asked.
Route::prefix('admin/support')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page', 'throttle:api'])
    ->name('admin.support.')->whereUuid(['thread', 'task', 'message'])->group(function (): void {
        Route::middleware('can:'.SupportPermissions::CHAT_ANSWER)->group(function (): void {
            Route::get('/', [SupportInboxController::class, 'index'])->name('index');
            Route::prefix('threads/{thread}')->name('threads.')->group(function (): void {
                Route::get('/', [SupportInboxController::class, 'show'])->name('show');
                Route::post('take', [SupportInboxController::class, 'take'])->name('take');
                Route::post('messages', [SupportInboxController::class, 'write'])->middleware(Idempotency::class)->name('write');
                Route::post('close', [SupportInboxController::class, 'close'])->name('close');
                Route::post('seen', [SupportInboxController::class, 'seen'])->name('seen');
                Route::post('number', [SupportInboxController::class, 'number'])->middleware('throttle:support_number')->name('number');
            });
        });
        Route::middleware('can:'.SupportPermissions::TASKS_WORK)->prefix('tasks')->name('tasks.')->group(function (): void {
            Route::get('/', [SupportTaskController::class, 'index'])->name('index');
            Route::post('{task}/take', [SupportTaskController::class, 'take'])->name('take');
            Route::post('{task}/number', [SupportTaskController::class, 'number'])->middleware('throttle:support_number')->name('number');
            Route::post('{task}/outcome', [SupportTaskController::class, 'outcome'])->name('outcome');
        });
        // Decision 32: the contact page. The medical lead comes in with the right of the complaints, and sees nothing else here.
        Route::middleware('can_any:'.SupportPermissions::CHAT_ANSWER.','.SupportPermissions::COMPLAINT_HANDLE)->prefix('contact')->name('contact.')->group(function (): void {
            Route::get('/', [ContactDeskController::class, 'index'])->name('index');
            Route::get('{message}', [ContactDeskController::class, 'show'])->name('show');
            foreach (['take' => 'take', 'seen' => 'seen', 'hand-over' => 'handOver', 'number' => 'number'] as $step => $method) {
                Route::post("{message}/{$step}", [ContactDeskController::class, $method])->middleware($step === 'number' ? 'throttle:support_number' : [])->name($step);
            }
            foreach (['complaint', 'done', 'spam'] as $step) {
                Route::post("{message}/{$step}", [ContactDeskController::class, $step])->middleware(Idempotency::class)->name($step);
            }
        });
        // Decision 34: who is woken at night. Admins only, each change with a fresh second step.
        Route::middleware('can:settings.edit')->prefix('alarm-phones')->name('alarm-phones.')->group(function (): void {
            Route::get('/', [AlarmPhoneController::class, 'index'])->name('index');
            Route::post('/', [AlarmPhoneController::class, 'ask'])->middleware('step_up')->name('ask');
            Route::post('confirm', [AlarmPhoneController::class, 'confirm'])->middleware('step_up')->name('confirm');
            Route::delete('{place}', [AlarmPhoneController::class, 'remove'])->middleware('step_up')->whereNumber('place')->name('remove');
        });
    });
