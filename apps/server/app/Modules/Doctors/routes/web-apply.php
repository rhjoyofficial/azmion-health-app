<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Doctors\Http\Controllers\Own\ApplicationController;
use App\Modules\Doctors\Http\Controllers\Own\DoctorConsentController;
use App\Modules\Doctors\Http\Controllers\Own\OwnCredentialsController;
use App\Modules\Doctors\Http\Controllers\Own\OwnFileController;
use App\Modules\Doctors\Http\Controllers\Own\OwnProfileController;
use App\Modules\Doctors\Http\Controllers\SignUp\DoctorSignUpController;
use App\Modules\Doctors\Http\Middleware\ClosedApplication;
use App\Modules\Doctors\Http\Middleware\OneUploadAtATime;
use App\Modules\Doctors\Http\Middleware\RegistrationOpen;
use App\Modules\Doctors\Http\Support\CredentialFileAnswer;
use App\Modules\Doctors\Policies\CredentialFilePolicy;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\Route;

// Group A, apply (plan-WP-11 decisions 4 to 18, 46, 47): the application, own documents, the onboarding consent and the own
// profile. The Policy abilities of an application have no model: the row is the one of who is signed in, so no address holds
// a doctor id. No route here carries `step_up`: an applicant is held by `can:` alone (decision 4). Every answer of a page is
// `no-store` (`auth-page`, R9 (6)). The sign-up pages at the end are for guests.
Route::prefix('console')->name('console.')->middleware(['auth', 'device-session', 'surface:console', 'idle', 'throttle:api'])->group(function (): void {
    Route::get('application', [ApplicationController::class, 'show'])->middleware(['auth-page', 'can:doctor_application_view'])->name('application');

    // A form of an old tab, on an application that was sent meanwhile, ends on its page and not on a bare 404 (ClosedApplication).
    Route::prefix('application')->name('application.')->middleware([ClosedApplication::class, 'can:doctor_application_edit'])->group(function (): void {
        Route::put('profile', [ApplicationController::class, 'saveProfile'])->name('profile');
        Route::put('qualifications', [ApplicationController::class, 'saveQualifications'])->name('qualifications');
        Route::put('specialities', [ApplicationController::class, 'saveSpecialities'])->name('specialities');
        Route::post('photo', [ApplicationController::class, 'uploadPhoto'])->middleware(['throttle:upload', OneUploadAtATime::class.':photo'])->name('photo');
        Route::post('credentials', [ApplicationController::class, 'uploadCredential'])->middleware(['throttle:upload', OneUploadAtATime::class.':files'])->name('credentials');
        Route::delete('credentials/{credential}', [ApplicationController::class, 'removeCredential'])->whereUuid('credential')->name('credentials.remove');
    });
    // The key first: after the first answer the application is closed, and a retry of that press must get the answer again, not a 404.
    Route::post('application/submit', [ApplicationController::class, 'submit'])
        ->middleware([ClosedApplication::class, Idempotency::class, 'can:doctor_application_submit'])->name('application.submit');

    // The PIN is in the form, not in a step before it: an applicant is asked once, for the thing that cannot be undone.
    Route::post('application/withdraw', [ApplicationController::class, 'withdraw'])
        ->middleware([ClosedApplication::class, 'throttle:second_step', 'can:doctor_application_withdraw'])->name('application.withdraw');

    Route::middleware('can:doctor_consent_give')->group(function (): void {
        Route::get('consent/doctor', [DoctorConsentController::class, 'show'])->middleware('auth-page')->name('consent.doctor');
        Route::post('consent/doctor', [DoctorConsentController::class, 'give'])->name('consent.doctor.give');
    });

    Route::middleware('can:'.PermissionKeys::DOCTOR_CREDENTIALS_UPLOAD_OWN)->group(function (): void {
        Route::get('credentials', [OwnCredentialsController::class, 'index'])->middleware('auth-page')->name('credentials');
        Route::post('credentials', [OwnCredentialsController::class, 'store'])->middleware(['throttle:upload', OneUploadAtATime::class.':files'])->name('credentials.upload');
    });

    Route::middleware('can:'.PermissionKeys::DOCTOR_APPLICATION_SUBMIT_OWN)->group(function (): void {
        Route::get('profile', [OwnProfileController::class, 'edit'])->middleware('auth-page')->name('profile');
        Route::put('profile', [OwnProfileController::class, 'update'])->name('profile.save');
        Route::post('profile/change', [OwnProfileController::class, 'change'])->middleware(['throttle:upload', OneUploadAtATime::class.':photo'])->name('profile.change');
    });
});

// Its name is the one CredentialFileAnswer signs links for, so it stands outside the `console.` names.
Route::get('console/files/credential/{file}', OwnFileController::class)->whereUuid('file')
    ->middleware(['auth', 'device-session', 'surface:console', 'idle', 'throttle:api', 'can:'.CredentialFilePolicy::VIEW.',file'])
    ->name(CredentialFileAnswer::OWNER_ROUTE);

// Group 3b (decisions 5 and 6): the public sign-up. Two limits by address stand on the steps that send an SMS or make an
// account; `otp_verify` and `second_step` count the tries. Off in the settings, every form answers 404 and the page says closed.
Route::prefix('console/sign-up')->name('console.sign-up')->middleware(['guest-surface:console', 'auth-page'])->group(function (): void {
    Route::get('/', [DoctorSignUpController::class, 'start'])->middleware('throttle:public');
    Route::get('account', [DoctorSignUpController::class, 'showAccount'])->middleware('throttle:public')->name('.account');

    Route::middleware(RegistrationOpen::class)->group(function (): void {
        Route::post('code', [DoctorSignUpController::class, 'sendCode'])->middleware(['throttle:otp_send', 'throttle:doctor_registration'])->name('.code');
        Route::post('verify', [DoctorSignUpController::class, 'verify'])->middleware('throttle:otp_verify')->name('.verify');
        Route::post('account', [DoctorSignUpController::class, 'register'])->middleware(['throttle:second_step', 'throttle:doctor_registration'])->name('.account.submit');
        Route::post('cancel', [DoctorSignUpController::class, 'cancel'])->middleware('throttle:public')->name('.cancel');
    });
});
