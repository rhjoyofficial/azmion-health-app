<?php

declare(strict_types=1);

use App\Modules\Booking\Http\Controllers\Web\BookingChangeController;
use App\Modules\Booking\Http\Controllers\Web\BookingController;
use App\Modules\Booking\Http\Controllers\Web\BookingStepController;
use App\Modules\Booking\Http\Controllers\Web\IntakeController;
use App\Modules\Booking\Http\Controllers\Web\NewDoctorController;
use App\Modules\Booking\Http\Controllers\Web\VoiceNoteController;
use App\Modules\Booking\Support\BookingPermissions;
use Illuminate\Support\Facades\Route;

// WP-12a groups B (list, one booking, move, cancel) and C (form, voice, consent). Paying is in Payments/routes/web-pay.php. `person:bookings` lets a reader in with
// whom the bookings were shared; every write asks BookingAccess::side() again, which does not (decision 2).
Route::prefix('app')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page'])
    ->name('app.')->whereUuid(['person', 'booking', 'file'])->group(function (): void {
        $change = 'can:'.BookingPermissions::CHANGE;
        $fill = 'can:'.BookingPermissions::INTAKE_FILL;

        // The link names the file; the booking, and so the person, is found behind the signature, and the access is asked again.
        Route::get('bookings/voice-notes/{file}', [VoiceNoteController::class, 'show'])
            ->middleware(['signed', 'can:'.BookingPermissions::INTAKE_READ, 'throttle:api'])->name('bookings.voice-notes.show');

        Route::prefix('people/{person}/bookings')->name('people.bookings.')->group(function () use ($change, $fill): void {
            Route::get('/', [BookingController::class, 'index'])->middleware([$change, 'throttle:api', 'person:bookings'])->name('index');
            Route::get('{booking}', [BookingController::class, 'show'])->middleware([$change, 'throttle:api', 'person:bookings'])->name('show');
            Route::put('{booking}/intake', [IntakeController::class, 'update'])->middleware([$fill, 'throttle:api', 'person:bookings'])->name('intake');
            Route::post('{booking}/voice-note', [VoiceNoteController::class, 'store'])->middleware([$fill, 'throttle:upload', 'person:bookings'])->name('voice-note.store');
            Route::delete('{booking}/voice-note', [VoiceNoteController::class, 'destroy'])->middleware([$fill, 'throttle:upload', 'person:bookings'])->name('voice-note.destroy');
            Route::post('{booking}/consent', [BookingStepController::class, 'consent'])->middleware(['can:'.BookingPermissions::CONSENT, 'throttle:api', 'person:bookings'])->name('consent');
            // WP-19b: what a doctor who cannot come did. The yes costs money, so it needs both scopes.
            Route::get('{booking}/new-doctor', [NewDoctorController::class, 'show'])->middleware([$change, 'throttle:api', 'person:bookings'])->name('new-doctor');
            Route::post('{booking}/new-doctor/accept', [NewDoctorController::class, 'accept'])
                ->middleware(['can:payments.fee_difference.decide', 'throttle:booking_write', 'person:bookings', 'person:payments'])->name('new-doctor.accept');
            Route::post('{booking}/new-doctor/decline', [NewDoctorController::class, 'decline'])->middleware([$change, 'throttle:api', 'person:bookings'])->name('new-doctor.decline');
            Route::post('{booking}/new-time/ok', [NewDoctorController::class, 'agree'])->middleware([$change, 'throttle:api', 'person:bookings'])->name('new-time.ok');
            Route::post('{booking}/move', [BookingChangeController::class, 'move'])->middleware([$change, 'throttle:booking_write', 'person:bookings'])->name('move');
            // Never `booking_write`: whoever has used up that hour can still cancel.
            Route::post('{booking}/cancel', [BookingChangeController::class, 'cancel'])->middleware([$change, 'throttle:api', 'person:bookings'])->name('cancel');
        });
    });
