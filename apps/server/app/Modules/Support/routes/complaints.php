<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Support\Http\Controllers\ComplaintController;
use App\Modules\Support\Http\Controllers\ComplaintDeskController;
use App\Modules\Support\Http\Controllers\QuestionController;
use App\Modules\Support\Support\SupportPermissions;
use Illuminate\Support\Facades\Route;

// WP-15b, complaints (decisions 26 to 31). Whose case it is is asked by the Actions; every no about one of them is a 404.

// The one who complains: a patient or a doctor.
foreach (['app' => ['consent-current'], 'console' => []] as $surface => $more) {
    Route::prefix("{$surface}/complaints")->middleware(['auth', 'device-session', "surface:{$surface}", 'idle', ...$more, 'auth-page', 'can:'.SupportPermissions::COMPLAINT_FILE])
        ->name("{$surface}.complaints.")->whereUuid('complaint')->group(function (): void {
            Route::get('/', [ComplaintController::class, 'index'])->middleware('throttle:api')->name('index');
            Route::get('{complaint}', [ComplaintController::class, 'show'])->middleware('throttle:api')->name('show');
            Route::middleware(['throttle:support_write', Idempotency::class])->group(function (): void {
                Route::post('/', [ComplaintController::class, 'file'])->name('file');
                Route::post('{complaint}/messages', [ComplaintController::class, 'write'])->name('write');
                Route::post('{complaint}/accept', [ComplaintController::class, 'accept'])->name('accept');
                Route::post('{complaint}/reopen', [ComplaintController::class, 'reopen'])->name('reopen');
            });
        });
}

// Our people: the admin panel, and the console for a supervisor, whose login is the one of a doctor.
foreach (['admin' => 'complaints', 'console' => 'shift-complaints'] as $surface => $path) {
    Route::prefix("{$surface}/{$path}")->middleware(['auth', 'device-session', "surface:{$surface}", 'idle', 'auth-page', 'can:'.SupportPermissions::COMPLAINT_HANDLE, 'throttle:api'])
        ->name("{$surface}.{$path}.")->whereUuid('complaint')->group(function () use ($surface): void {
            Route::get('/', [ComplaintDeskController::class, 'index'])->name('index');
            if ($surface === 'admin') {
                Route::get('list', [ComplaintDeskController::class, 'withoutNames'])->name('list');
            }
            Route::get('{complaint}', [ComplaintDeskController::class, 'show'])->name('show');
            foreach (['take', 'seen', 'topic', 'visit', 'clinical', 'number'] as $step) {
                Route::post("{complaint}/{$step}", [ComplaintDeskController::class, $step])->middleware($step === 'number' ? 'throttle:support_number' : [])->name($step);
            }
            // What is written down is written once, also when the button is pressed twice.
            foreach (['notes' => 'note', 'reply' => 'reply', 'ask-doctor' => 'ask', 'resolve' => 'resolve', 'escalate' => 'escalate'] as $step => $method) {
                Route::post("{complaint}/{$step}", [ComplaintDeskController::class, $method])->middleware(Idempotency::class)->name($step);
            }
        });
}

// The doctor who is asked: a question of ours, never the complaint.
Route::prefix('console/questions')->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page', 'can:'.SupportPermissions::QUESTION_ANSWER])
    ->name('console.questions.')->whereUuid('statement')->group(function (): void {
        Route::get('/', [QuestionController::class, 'index'])->middleware('throttle:api')->name('index');
        Route::get('{statement}', [QuestionController::class, 'show'])->middleware('throttle:api')->name('show');
        Route::post('{statement}/answer', [QuestionController::class, 'answer'])->middleware(['throttle:support_write', Idempotency::class])->name('answer');
    });
