<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Support\Http\Controllers\Api\DoctorReviewsController;
use App\Modules\Support\Http\Controllers\Api\EmergencyInfoController;
use App\Modules\Support\Http\Controllers\Api\NoticesController;
use App\Modules\Support\Http\Controllers\Api\OwnComplaintsController;
use App\Modules\Support\Http\Controllers\Api\OwnReviewController;
use App\Modules\Support\Http\Controllers\Api\OwnSupportController;
use App\Modules\Support\Support\SupportPermissions;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

// WP-15a below `api/v1` (spec/05 M09): the own notices. The admin side is web only, and no door is open for an SMS service
// (`/webhooks/sms/*`) before there is one.
Route::prefix('me/notifications')->middleware(['auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient,app:doctor', 'consent-current', 'auth-page', 'can:'.SupportPermissions::NOTICES, 'throttle:api'])
    ->name('api.me.notifications.')->group(function (): void {
        Route::get('/', [NoticesController::class, 'index'])->name('index');
        Route::post('read', [NoticesController::class, 'read'])->name('read');
    });

// WP-15b, for everybody: nobody is asked who they are, so the answer may be kept (decision 33).
Route::get('emergency-info', EmergencyInfoController::class)->middleware(['cache.headers:public;max_age=3600;stale_if_error=604800;etag', 'throttle:public'])->name('api.emergency-info');

// WP-15b, writing to us and the own complaints (decisions 21 to 28), on the Actions of the website.
$ownApp = ['auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient,app:doctor', 'consent-current', 'auth-page'];
$write = ['throttle:support_write', Idempotency::class];

Route::prefix('support')->middleware([...$ownApp, 'can:'.SupportPermissions::CHAT_USE])->name('api.support.')->whereUuid('thread')->group(function () use ($write): void {
    Route::get('threads', [OwnSupportController::class, 'index'])->middleware('throttle:api')->name('index');
    Route::post('threads', [OwnSupportController::class, 'open'])->middleware($write)->name('open');
    Route::post('threads/{thread}/messages', [OwnSupportController::class, 'write'])->middleware($write)->name('write');
    Route::post('callback-requests', [OwnSupportController::class, 'callBack'])->middleware($write)->name('call-back');
});

Route::prefix('complaints')->middleware([...$ownApp, 'can:'.SupportPermissions::COMPLAINT_FILE])->name('api.complaints.')->whereUuid('complaint')->group(function () use ($write): void {
    Route::get('/', [OwnComplaintsController::class, 'index'])->middleware('throttle:api')->name('index');
    Route::get('{complaint}', [OwnComplaintsController::class, 'show'])->middleware('throttle:api')->name('show');
    Route::post('/', [OwnComplaintsController::class, 'file'])->middleware($write)->name('file');
    Route::post('{complaint}/messages', [OwnComplaintsController::class, 'write'])->middleware($write)->name('write');
    Route::post('{complaint}/accept', [OwnComplaintsController::class, 'accept'])->middleware($write)->name('accept');
    Route::post('{complaint}/reopen', [OwnComplaintsController::class, 'reopen'])->middleware($write)->name('reopen');
});

// WP-15c, reviews: the public number of a doctor for everybody (decision 38), the own review of a consult for the patient's side (35, 39).
Route::get('doctors/{id}/reviews', DoctorReviewsController::class)->middleware('throttle:public')->name('api.doctors.reviews');

Route::prefix('consults/{consult}/reviews')->middleware(['auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient', 'consent-current', 'auth-page', 'can:'.SupportPermissions::RATINGS_GIVE])
    ->name('api.review.')->whereUuid('consult')->group(function () use ($write): void {
        Route::get('/', [OwnReviewController::class, 'show'])->middleware('throttle:api')->name('show');
        Route::post('/', [OwnReviewController::class, 'give'])->middleware($write)->name('give');
        Route::delete('/', [OwnReviewController::class, 'takeBack'])->middleware('throttle:support_write')->name('take-back');
    });
