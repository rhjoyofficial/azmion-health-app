<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Calls\Http\Middleware\CallPageHeaders;
use App\Modules\DoctorPortal\Http\Controllers\ChatsController;
use App\Modules\DoctorPortal\Http\Controllers\EmergencyAccessController;
use App\Modules\DoctorPortal\Http\Controllers\HistoryController;
use App\Modules\DoctorPortal\Http\Controllers\NotesController;
use App\Modules\DoctorPortal\Http\Controllers\NumbersController;
use App\Modules\DoctorPortal\Http\Controllers\TemplatesController;
use App\Modules\DoctorPortal\Http\Controllers\UnfinishedController;
use App\Modules\DoctorPortal\Http\Controllers\WorkController;
use App\Modules\DoctorPortal\Support\WorkPermissions;
use App\Modules\Prescriptions\Support\RxPermissions;
use Illuminate\Support\Facades\Route;

// The working place of a doctor (plan-WP-19, routes). The keys say what a doctor may do at all; whose consult it is, is asked behind each.
Route::prefix('console/consults/{consult}')->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page'])->name('console.consults.')
    ->whereUuid(['consult', 'prescription', 'item'])->group(function (): void {
        // The headers of a call page: the call stands in it.
        Route::get('work', [WorkController::class, 'show'])->middleware(['can:'.WorkPermissions::NOTES, 'throttle:api', CallPageHeaders::class])->name('work');
        Route::prefix('notes')->middleware('can:'.WorkPermissions::NOTES)->name('notes.')->group(function (): void {
            Route::get('/', [NotesController::class, 'show'])->middleware('throttle:api')->name('show');
            Route::put('/', [NotesController::class, 'save'])->middleware('throttle:work_write')->name('save');
            Route::post('correct', [NotesController::class, 'correct'])->middleware(['throttle:work_write', Idempotency::class])->name('correct');
        });
        Route::prefix('history')->middleware(['can:'.WorkPermissions::HISTORY, 'throttle:api'])->name('history.')->group(function (): void {
            Route::get('/', [HistoryController::class, 'show'])->name('show');
            Route::get('{part}', [HistoryController::class, 'more'])->whereIn('part', ['prescriptions', 'notes', 'papers'])->name('more');
            Route::get('prescriptions/{prescription}', [HistoryController::class, 'prescription'])->name('prescription');
            Route::get('papers/{item}', [HistoryController::class, 'paper'])->name('paper');
        });
    });

// The own templates and favourites (plan-WP-19 decision 10).
Route::prefix('console')->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page', 'can:'.WorkPermissions::TEMPLATES])->name('console.')
    ->whereUuid(['template', 'favourite'])->group(function (): void {
        Route::get('templates', [TemplatesController::class, 'index'])->middleware('throttle:api')->name('templates.index');
        Route::get('templates/mine', [TemplatesController::class, 'mine'])->middleware('throttle:api')->name('templates.mine');
        Route::middleware('throttle:work_write')->group(function (): void {
            Route::post('templates', [TemplatesController::class, 'store'])->name('templates.store');
            Route::post('templates/{template}/take', [TemplatesController::class, 'take'])->name('templates.take');
            Route::put('templates/{template}', [TemplatesController::class, 'rename'])->name('templates.rename');
            Route::delete('templates/{template}', [TemplatesController::class, 'destroy'])->name('templates.destroy');
            Route::put('favourites', [TemplatesController::class, 'keep'])->name('favourites.keep');
            Route::delete('favourites/{favourite}', [TemplatesController::class, 'drop'])->name('favourites.drop');
        });
    });

// The inbox of the chats (plan-WP-19 decision 24). Who has the chat, and who leads the shift, is asked behind each.
Route::prefix('console/chats')->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page'])->name('console.chats.')->whereUuid('chat')->group(function (): void {
    // Whoever only leads the shift comes in too, to give a chat to another doctor, and sees nothing of the patient (ReadInbox).
    Route::get('/', [ChatsController::class, 'index'])->middleware(['can_any:'.WorkPermissions::CHAT_ANSWER.','.BookingPermissions::QUEUE_ASSIGN, 'throttle:api'])->name('index');
    Route::middleware('can:'.WorkPermissions::CHAT_ANSWER)->group(function (): void {
        Route::get('{chat}', [ChatsController::class, 'show'])->middleware('throttle:api')->name('show');
        Route::post('{chat}/answer', [ChatsController::class, 'answer'])->middleware(['throttle:work_write', Idempotency::class])->name('answer');
        Route::post('{chat}/give-back', [ChatsController::class, 'giveBack'])->middleware('throttle:work_write')->name('give-back');
    });
    Route::post('{chat}/claim', [ChatsController::class, 'claim'])->middleware(['can:'.WorkPermissions::CHAT_CLAIM, 'throttle:work_write'])->name('claim');
    Route::post('{chat}/take-back', [ChatsController::class, 'takeBack'])->middleware(['can:'.BookingPermissions::QUEUE_ASSIGN, 'throttle:work_write'])->name('take-back');
});

// What a doctor left open, for a supervisor. The controller asks the role behind the key.
Route::get('console/office/unfinished', UnfinishedController::class)->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page', 'can:'.RxPermissions::CLOSE_FOR_DOCTOR, 'throttle:api'])->name('console.office.unfinished');

// The numbers of a doctor (plan-WP-19 decision 25).
Route::get('console/performance', [NumbersController::class, 'own'])->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page', 'can:'.WorkPermissions::PERFORMANCE, 'throttle:api'])->name('console.performance');
Route::get('admin/doctors/{doctor}/performance', [NumbersController::class, 'ofDoctor'])->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'can:'.WorkPermissions::PERFORMANCE, 'throttle:api'])->whereUuid('doctor')->name('admin.doctors.performance');

// Emergency access of a doctor on duty (plan-WP-19 decision 22). The key opens nothing by itself: the shift and the patient of it are asked behind each.
Route::prefix('console/emergency-access')->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page', 'can:'.WorkPermissions::EMERGENCY_OPEN])
    ->name('console.emergency-access.')->whereUuid(['access', 'prescription', 'item'])->controller(EmergencyAccessController::class)->group(function (): void {
        Route::get('ask', 'ask')->middleware('throttle:api')->name('ask');
        Route::post('/', 'store')->middleware('throttle:emergency_access')->name('store');
        Route::middleware('throttle:api')->group(function (): void {
            Route::get('{access}', 'show')->name('show');
            Route::get('{access}/history', 'history')->name('history');
            Route::get('{access}/history/{part}', 'more')->whereIn('part', ['prescriptions', 'notes', 'papers'])->name('more');
            Route::get('{access}/history/prescriptions/{prescription}', 'prescription')->name('prescription');
            Route::get('{access}/history/papers/{item}', 'paper')->name('paper');
        });
    });
