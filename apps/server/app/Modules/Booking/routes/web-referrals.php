<?php

declare(strict_types=1);

use App\Modules\Booking\Http\Controllers\Web\ReferralController;
use App\Modules\Booking\Support\BookingPermissions;
use Illuminate\Support\Facades\Route;

// WP-12c: a referral of a doctor, answered and booked by the patient's side (plan-WP-12 decision 43). `person:manage` is the person and a
// manager of the family: a caregiver and a reader get the 404 of an unknown id, and so does a referral of somebody else.
Route::prefix('app/people/{person}/referrals')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page'])
    ->name('app.people.referrals.')->whereUuid(['person', 'referral'])->group(function (): void {
        $answer = ['can:'.BookingPermissions::REFERRAL_CONSENT, 'throttle:api', 'person:manage'];

        Route::get('/', [ReferralController::class, 'index'])->middleware($answer)->name('index');
        Route::get('{referral}', [ReferralController::class, 'show'])->middleware($answer)->name('show');
        Route::post('{referral}/accept', [ReferralController::class, 'accept'])->middleware($answer)->name('accept');
        Route::post('{referral}/decline', [ReferralController::class, 'decline'])->middleware($answer)->name('decline');
        Route::post('{referral}/bookings', [ReferralController::class, 'book'])->middleware(['can:'.BookingPermissions::BOOK, 'throttle:booking_write', 'person:manage'])->name('bookings');
    });
