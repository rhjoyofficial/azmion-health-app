<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Booking\Http\Controllers\Api\BookingsController;
use App\Modules\Booking\Http\Controllers\Api\BookingStepsController;
use App\Modules\Booking\Http\Controllers\Api\BookingStoreController;
use App\Modules\Booking\Http\Controllers\Api\DangerCheckController;
use App\Modules\Booking\Http\Controllers\Api\IntakeController;
use App\Modules\Booking\Http\Controllers\Api\PassOfferController;
use App\Modules\Booking\Http\Controllers\Api\PublicBookingController;
use App\Modules\Booking\Http\Controllers\Api\VoiceNotesController;
use App\Modules\Booking\Http\Middleware\TokenOrGuest;
use App\Modules\Booking\Support\BookingPermissions;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

// WP-12a below `api/v1` (spec/05 M04): the names of the spec, the Actions and limiters of the website. `/hw/*` is not here
// (decision 4). A booking stands alone in these addresses: BookingAccess::open() finds its person and asks for the access.

// Guests too, so each stands on the public list of RouteCoverageTest. `auth-page`: no answer is kept (no-store).
Route::middleware('auth-page')->name('api.')->group(function (): void {
    Route::get('doctors/{id}/slots', [PublicBookingController::class, 'slots'])->middleware('throttle:public')->name('doctors.slots');
    Route::get('emergency-help', [PublicBookingController::class, 'emergencyHelp'])->middleware('throttle:public')->name('emergency-help');
    Route::get('emergency-help/areas', [PublicBookingController::class, 'emergencyAreas'])->middleware('throttle:public')->name('emergency-help.areas');
    Route::post('danger-checks', [DangerCheckController::class, 'store'])->middleware([TokenOrGuest::class, 'throttle:danger_check'])->name('danger-checks.store');
});

Route::prefix('bookings')->middleware(['auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient', 'consent-current', 'auth-page'])
    ->name('api.bookings.')->whereUuid('booking')->group(function (): void {
        $change = 'can:'.BookingPermissions::CHANGE;
        $fill = 'can:'.BookingPermissions::INTAKE_FILL;

        Route::get('/', [BookingsController::class, 'index'])->middleware([$change, 'throttle:api'])->name('index');
        Route::post('/', BookingStoreController::class)->middleware(['can:'.BookingPermissions::BOOK, 'throttle:booking_write', Idempotency::class])->name('store');
        Route::post('{booking}/reschedule', [BookingsController::class, 'reschedule'])->middleware([$change, 'throttle:booking_write', 'if-match', Idempotency::class])->name('reschedule');
        Route::post('{booking}/cancel', [BookingsController::class, 'cancel'])->middleware([$change, 'throttle:api', 'if-match', Idempotency::class])->name('cancel');
        Route::get('{booking}/pass-offer', [PassOfferController::class, 'show'])->middleware([$change, 'throttle:api'])->name('pass-offer.show');
        Route::post('{booking}/pass-offer/decision', [PassOfferController::class, 'decide'])->middleware([$change, 'throttle:booking_write', Idempotency::class])->name('pass-offer.decide');
        Route::put('{booking}/intake', [IntakeController::class, 'update'])->middleware([$fill, 'throttle:api', 'if-match'])->name('intake.update');
        Route::post('{booking}/voice-notes', [VoiceNotesController::class, 'store'])->middleware([$fill, 'throttle:upload'])->name('voice-notes.store');
        Route::post('{booking}/consent', [BookingStepsController::class, 'consent'])->middleware(['can:'.BookingPermissions::CONSENT, 'throttle:api'])->name('consent');
    });

// The patient's side and the doctor of the booking (decision 6): the token says whose rule is asked.
Route::prefix('bookings/{booking}')->middleware(['auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient,app:doctor', 'consent-current', 'auth-page', 'can:'.BookingPermissions::INTAKE_READ, 'throttle:api'])
    ->name('api.bookings.')->whereUuid(['booking', 'note'])->group(function (): void {
        Route::get('/', [BookingsController::class, 'show'])->name('show');
        Route::get('intake', [IntakeController::class, 'show'])->name('intake.show');
        Route::get('voice-notes/{note}', [VoiceNotesController::class, 'show'])->name('voice-notes.show');
        Route::get('voice-notes/{note}/sound', [VoiceNotesController::class, 'sound'])->name('voice-notes.sound');
    });
