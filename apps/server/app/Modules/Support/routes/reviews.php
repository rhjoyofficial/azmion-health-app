<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Support\Http\Controllers\DoctorNoteController;
use App\Modules\Support\Http\Controllers\ReviewController;
use App\Modules\Support\Http\Controllers\ReviewDeskController;
use App\Modules\Support\Support\SupportPermissions;
use Illuminate\Support\Facades\Route;

// WP-15c, reviews (decisions 35 to 39). Whose consult it is, and who may decide about which review, is asked by the Actions; a no is a 404.

Route::prefix('app/consults/{consult}/review')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page', 'can:'.SupportPermissions::RATINGS_GIVE])
    ->name('app.review.')->whereUuid('consult')->group(function (): void {
        Route::get('/', [ReviewController::class, 'show'])->middleware('throttle:api')->name('show');
        Route::post('/', [ReviewController::class, 'give'])->middleware(['throttle:support_write', Idempotency::class])->name('give');
        Route::delete('/', [ReviewController::class, 'takeBack'])->middleware('throttle:support_write')->name('take-back');
    });

Route::post('console/consults/{consult}/feedback', DoctorNoteController::class)
    ->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page', 'can:'.SupportPermissions::RATINGS_GIVE, 'throttle:support_write', Idempotency::class])
    ->whereUuid('consult')->name('console.consults.feedback');

// The medical lead reads the notes of the doctors, and decides about no review: the Action asks for the role.
Route::get('admin/consult-notes', [ReviewDeskController::class, 'notes'])
    ->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page', 'can:'.SupportPermissions::COMPLAINT_HANDLE, 'throttle:api'])->name('admin.consult-notes');

Route::prefix('admin/reviews')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page', 'can:'.SupportPermissions::REVIEWS_MODERATE, 'throttle:api'])
    ->name('admin.reviews.')->whereUuid('review')->group(function (): void {
        Route::get('/', [ReviewDeskController::class, 'index'])->name('index');
        Route::post('{review}/publish', [ReviewDeskController::class, 'publish'])->name('publish');
        Route::post('{review}/publish-stars', [ReviewDeskController::class, 'publishStars'])->name('publish-stars');
        Route::post('{review}/refuse', [ReviewDeskController::class, 'refuse'])->name('refuse');
        Route::post('{review}/take-down', [ReviewDeskController::class, 'takeDown'])->name('take-down');
    });
