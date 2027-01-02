<?php

declare(strict_types=1);

use App\Modules\Admin\Actions\Incidents\ReportIncident;
use App\Modules\Admin\Http\Controllers\EmergencyReviewController;
use App\Modules\Admin\Http\Controllers\IncidentController;
use App\Modules\Admin\Http\Controllers\IncidentReportController;
use App\Modules\Admin\Http\Controllers\OwnQualityController;
use App\Modules\Admin\Http\Controllers\QualityReviewController;
use App\Modules\Admin\Http\Controllers\RecordingRequestController;
use App\Modules\Admin\Support\IncidentReaders;
use App\Modules\Admin\Support\RecordingOffice;
use App\Modules\Calls\Support\CallPermissions;
use App\Modules\Foundation\Support\EmergencyReviews;
use Illuminate\Support\Facades\Route;

// Requests for older recordings and the quality review (plan-WP-16 decisions 36 and 38). The film itself plays through the routes of Calls.
// Deciding and delivering open a patient's film, so both ask for the PIN again. A decision needs no idempotency key: the locked row takes one answer, and the second press gets 409 `already_decided`.
Route::post('app/people/{person}/consults/{consult}/recording/request', [RecordingRequestController::class, 'ask'])->whereUuid(['person', 'consult'])
    ->middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page', 'can:'.RecordingOffice::ASK, 'person:recordings', 'throttle:call_write'])
    ->name('app.people.consults.recording.request');

Route::prefix('admin')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'throttle:api'])->name('admin.')->group(function (): void {
    Route::prefix('recording-requests')->name('recording-requests.')->group(function (): void {
        Route::get('/', [RecordingRequestController::class, 'index'])->middleware('can_any:'.RecordingOffice::DECIDE.','.RecordingOffice::DELIVER)->name('index');
        Route::post('{recordingRequest}/decide', [RecordingRequestController::class, 'decide'])->whereUuid('recordingRequest')
            ->middleware(['can:'.RecordingOffice::DECIDE, 'step_up'])->name('decide');
        Route::post('{recordingRequest}/deliver', [RecordingRequestController::class, 'deliver'])->whereUuid('recordingRequest')
            ->middleware(['can:'.RecordingOffice::DELIVER, 'step_up'])->name('deliver');
    });
    // Emergency accesses (plan-WP-19 decision 23). A second press gets 409 `emergency_reviewed` from the locked row, so no idempotency key.
    Route::prefix('emergency-access')->middleware('can:'.EmergencyReviews::REVIEW)->name('emergency-access.')->group(function (): void {
        Route::get('/', [EmergencyReviewController::class, 'index'])->name('index');
        Route::post('{access}/review', [EmergencyReviewController::class, 'store'])->whereUuid('access')->name('review');
    });
    // An incident of anybody of the office (plan-WP-19 decision 26).
    Route::prefix('incidents')->middleware('can:'.ReportIncident::REPORT)->name('incidents.')->group(function (): void {
        Route::get('new', [IncidentReportController::class, 'admin'])->name('create');
        Route::post('/', [IncidentReportController::class, 'store'])->middleware('throttle:booking_write')->name('store');
    });
    Route::prefix('quality-reviews')->middleware('can:'.RecordingOffice::REVIEW)->name('quality-reviews.')->group(function (): void {
        Route::get('/', [QualityReviewController::class, 'index'])->name('index');
        Route::get('{review}', [QualityReviewController::class, 'show'])->whereUuid('review')->name('show');
        Route::post('{review}', [QualityReviewController::class, 'store'])->whereUuid('review')->name('store');
    });
});

Route::get('console/quality', OwnQualityController::class)->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page', 'can:'.CallPermissions::WATCH, 'throttle:api'])
    ->name('console.quality');

Route::prefix('console/incidents')->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page', 'can:'.ReportIncident::REPORT, 'throttle:api'])->name('console.incidents.')->group(function (): void {
    Route::get('new', [IncidentReportController::class, 'console'])->name('create');
    Route::post('/', [IncidentReportController::class, 'store'])->middleware('throttle:booking_write')->name('store');
});

// Looking into incidents (AD-29, plan-WP-24 decision 16): the admin panel, and the console for a supervisor, whose login is the one of a doctor.
foreach (['admin', 'console'] as $surface) {
    Route::prefix("{$surface}/incidents")->middleware(['auth', 'device-session', "surface:{$surface}", 'idle', 'auth-page', 'can:'.IncidentReaders::INVESTIGATE, 'throttle:api'])->name("{$surface}.incidents.")
        ->whereUuid('incident')->group(function (): void {
            Route::get('/', [IncidentController::class, 'index'])->name('index');
            Route::get('{incident}', [IncidentController::class, 'show'])->name('show');
            foreach (['take', 'note', 'action', 'close', 'again', 'raise'] as $step) {
                Route::post("{incident}/{$step}", [IncidentController::class, $step])->middleware('throttle:booking_write')->name($step);
            }
        });
}
