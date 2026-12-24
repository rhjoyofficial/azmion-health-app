<?php

declare(strict_types=1);

use App\Modules\Doctors\Http\Controllers\Review\CredentialFileController;
use App\Modules\Doctors\Http\Controllers\Review\DoctorAccountController;
use App\Modules\Doctors\Http\Controllers\Review\DoctorApplicationController;
use App\Modules\Doctors\Http\Controllers\Review\DoctorController;
use App\Modules\Doctors\Http\Controllers\Review\DocumentTypeController;
use App\Modules\Doctors\Policies\DoctorAdminPolicy;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\Route;

// Group B, review (plan-WP-11 decisions 11, 14 to 23, 47, 50): the applications, the documents, the list and the page of
// the doctors, the document types. Every route names its key; what the plan marks STEP carries `step_up`, and the Actions
// ask both again. No answer of a page here is kept by a browser or a proxy (`auth-page`: no-store; R9, M6).
// The ids are not bound to models: each controller asks for the row with the rule of its own page, and a miss is a 404.
Route::prefix('admin')
    ->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page'])
    ->name('admin.')
    ->whereUuid(['doctor', 'credential', 'file', 'type'])
    ->group(function (): void {
        $decide = 'can:'.PermissionKeys::DOCTOR_APPLICATIONS_DECIDE;
        $suspend = 'can:'.PermissionKeys::DOCTORS_SUSPEND;
        $approve = 'can:'.PermissionKeys::DOCTOR_CREDENTIALS_APPROVE;
        $types = 'can:'.PermissionKeys::SPECIALITIES_MANAGE;
        $files = 'can_any:'.PermissionKeys::DOCTOR_APPLICATIONS_DECIDE.','.PermissionKeys::DOCTOR_CREDENTIALS_APPROVE;
        $phone = 'can:'.PermissionKeys::ROLES_MANAGE;
        $reset = 'can:'.PermissionKeys::SECOND_STEP_RESET;
        $unlock = 'can:'.PermissionKeys::USERS_UNLOCK;
        $doctors = 'can_any:'.implode(',', DoctorAdminPolicy::OPENED_BY);

        Route::get('doctor-applications', [DoctorApplicationController::class, 'index'])->middleware([$decide, 'throttle:api'])->defaults('surface', 'admin')->name('doctor-applications.index');
        Route::get('doctor-applications/{doctor}', [DoctorApplicationController::class, 'show'])->middleware([$decide, 'throttle:api'])->defaults('surface', 'admin')->name('doctor-applications.show');
        Route::post('doctor-applications/{doctor}/start-review', [DoctorApplicationController::class, 'startReview'])->middleware([$decide, 'throttle:api'])->defaults('surface', 'admin')->name('doctor-applications.start-review');
        Route::post('doctor-applications/{doctor}/decision', [DoctorApplicationController::class, 'decide'])->middleware([$decide, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('doctor-applications.decide');
        Route::put('doctor-applications/{doctor}/retention', [DoctorApplicationController::class, 'retention'])->middleware([$decide, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('doctor-applications.retention');

        Route::post('doctors/credential-files/{file}/link', [CredentialFileController::class, 'link'])->middleware([$files, 'throttle:api'])->defaults('surface', 'admin')->name('doctors.credential-file.link');
        Route::get('doctors/credential-files/{file}', [CredentialFileController::class, 'show'])->middleware([$files, 'throttle:api'])->defaults('surface', 'admin')->name('doctors.credential-file');

        Route::get('doctors', [DoctorController::class, 'index'])->middleware([$doctors, 'throttle:api'])->defaults('surface', 'admin')->name('doctors.index');
        Route::post('doctors/find', [DoctorAccountController::class, 'find'])->middleware([$reset, 'throttle:patient_lookup'])->defaults('surface', 'admin')->name('doctors.find');
        Route::get('doctors/{doctor}', [DoctorController::class, 'show'])->middleware([$doctors, 'throttle:api'])->defaults('surface', 'admin')->name('doctors.show');
        Route::patch('doctors/{doctor}/status', [DoctorController::class, 'status'])->middleware([$suspend, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('doctors.status');
        Route::patch('doctors/{doctor}/identity', [DoctorController::class, 'identity'])->middleware([$decide, 'throttle:api'])->defaults('surface', 'admin')->name('doctors.identity');
        Route::put('doctors/{doctor}/specialities', [DoctorController::class, 'specialities'])->middleware([$decide, 'throttle:api'])->defaults('surface', 'admin')->name('doctors.specialities');
        Route::post('doctors/{doctor}/bmdc', [DoctorController::class, 'bmdc'])->middleware([$decide, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('doctors.bmdc');
        Route::post('doctors/{doctor}/profile-change/decision', [DoctorController::class, 'profileChange'])->middleware([$decide, 'throttle:api'])->defaults('surface', 'admin')->name('doctors.profile-change.decide');
        Route::post('doctors/{doctor}/credentials/{credential}/decision', [DoctorController::class, 'credential'])->middleware([$approve, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('doctors.credentials.decide');
        Route::patch('doctors/{doctor}/credentials/{credential}/dates', [DoctorController::class, 'credentialDates'])->middleware([$approve, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('doctors.credentials.dates');
        Route::post('doctors/{doctor}/phone', [DoctorAccountController::class, 'phone'])->middleware([$phone, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('doctors.phone');
        Route::post('doctors/{doctor}/second-step/reset', [DoctorAccountController::class, 'resetSecondStep'])->middleware([$reset, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('doctors.second-step.reset');
        Route::post('doctors/{doctor}/unlock', [DoctorAccountController::class, 'unlock'])->middleware([$unlock, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('doctors.unlock');

        Route::get('doctor-document-types', [DocumentTypeController::class, 'index'])->middleware([$types, 'throttle:api'])->defaults('surface', 'admin')->name('doctor-document-types.index');
        Route::post('doctor-document-types', [DocumentTypeController::class, 'store'])->middleware([$types, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('doctor-document-types.store');
        Route::patch('doctor-document-types/{type}', [DocumentTypeController::class, 'update'])->middleware([$types, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('doctor-document-types.update');
    });
