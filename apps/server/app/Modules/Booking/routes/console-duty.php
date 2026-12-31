<?php

declare(strict_types=1);

use App\Modules\Booking\Http\Controllers\Console\DutyDeskController;
use App\Modules\Booking\Http\Controllers\FormWithReasonController;
use App\Modules\Booking\Support\BookingPermissions;
use Illuminate\Support\Facades\Route;

// WP-12b group G, the duty desk (plan-WP-12, route table 12b). The key opens the page; whose offer, whose patient and whose shift it is
// is asked in each Action, and a no is the 404 of an unknown id.
Route::prefix('console/duty')->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page', 'throttle:api'])
    ->name('console.duty.')->whereUuid(['entry', 'booking', 'file'])->group(function (): void {
        $answer = 'can:'.BookingPermissions::OFFER_ANSWER;
        $assign = 'can:'.BookingPermissions::QUEUE_ASSIGN;

        Route::get('/', [DutyDeskController::class, 'index'])->middleware('can:'.BookingPermissions::QUEUE_READ_OWN)->name('index');
        Route::post('offers/{entry}/accept', [DutyDeskController::class, 'accept'])->middleware($answer)->name('accept');
        Route::post('offers/{entry}/decline', [DutyDeskController::class, 'decline'])->middleware($answer)->name('decline');

        // plan-WP-19 decision 20: the board, and the form of a patient of this shift with a written reason.
        Route::get('board', [DutyDeskController::class, 'board'])->middleware('can:'.BookingPermissions::QUEUE_READ_OWN)->name('board');
        $form = [$assign, 'can:'.BookingPermissions::INTAKE_READ];
        Route::post('bookings/{booking}/form', [FormWithReasonController::class, 'show'])->middleware($form)->name('forms.show');
        Route::get('forms/voice-notes/{file}', [FormWithReasonController::class, 'voiceNote'])->middleware([...$form, 'signed'])->name('forms.voice-note');

        Route::get('queue', [DutyDeskController::class, 'queue'])->middleware($assign)->name('queue');
        Route::post('queue/{entry}/offer', [DutyDeskController::class, 'offer'])->middleware($assign)->name('queue.offer');
        Route::post('queue/{entry}/back', [DutyDeskController::class, 'back'])->middleware($assign)->name('queue.back');
        Route::post('queue/{entry}/not-taken-place', [DutyDeskController::class, 'notTakenPlace'])->middleware($assign)->name('queue.not-taken-place');
    });
