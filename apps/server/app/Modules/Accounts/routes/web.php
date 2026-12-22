<?php

declare(strict_types=1);

use App\Modules\Accounts\Http\Controllers\Web\CaregiverController;
use App\Modules\Accounts\Http\Controllers\Web\ConsentController;
use App\Modules\Accounts\Http\Controllers\Web\DependantController;
use App\Modules\Accounts\Http\Controllers\Web\FamilyController;
use App\Modules\Accounts\Http\Controllers\Web\FreezeController;
use App\Modules\Accounts\Http\Controllers\Web\HealthRowsController;
use App\Modules\Accounts\Http\Controllers\Web\InvitationController;
use App\Modules\Accounts\Http\Controllers\Web\LostNumberController;
use App\Modules\Accounts\Http\Controllers\Web\NumberMoveObjectionController;
use App\Modules\Accounts\Http\Controllers\Web\PhoneMoveController;
use App\Modules\Accounts\Http\Controllers\Web\PreferencesController;
use App\Modules\Accounts\Http\Controllers\Web\ProfileController;
use App\Modules\Accounts\Http\Controllers\Web\SignUpController;
use App\Modules\Accounts\Support\AccountPermissions;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\Route;

// Accounts web routes (plan-WP-07): loaded by the AccountsServiceProvider inside the web group (session, CSRF, SetLocale).
// One owner per file; each group adds its routes in its own block.

// Group C (flows): patient sign-up WB-15 (decision 36) and the re-consent gate of a sign-in (decision 33). Guests.
Route::prefix('app')->middleware(['guest-surface:app', 'auth-page'])->name('app.')->group(function (): void {
    Route::get('sign-up/consent', [SignUpController::class, 'showConsent'])->middleware('throttle:public')->name('sign-up.consent');
    Route::post('sign-up/consent', [SignUpController::class, 'submitConsent'])->middleware('throttle:public')->name('sign-up.consent.submit');
    Route::get('sign-up/details', [SignUpController::class, 'showDetails'])->middleware('throttle:public')->name('sign-up.details');
    Route::post('sign-up/details', [SignUpController::class, 'submitDetails'])->middleware('throttle:second_step')->name('sign-up.details.submit');
    Route::post('sign-up/back', [SignUpController::class, 'back'])->middleware('throttle:public')->name('sign-up.back');
    Route::post('sign-up/cancel', [SignUpController::class, 'cancel'])->middleware('throttle:public')->name('sign-up.cancel');
    Route::get('sign-in/gates/consent', [ConsentController::class, 'showGate'])->middleware('throttle:public')->name('sign-in.gates.consent');
    Route::post('sign-in/gates/consent', [ConsentController::class, 'submitGate'])->middleware('throttle:second_step')->name('sign-in.gates.consent.submit');
});

// Group C (flows): the freeze link (R12): GET asks, POST (CSRF) freezes. Public by design: it is the owner's way back in.
Route::get('freeze/{token}', [FreezeController::class, 'show'])->middleware(['auth-page', 'throttle:public'])->name('freeze');
Route::post('freeze/{token}', [FreezeController::class, 'freeze'])->middleware(['auth-page', 'throttle:public'])->name('freeze.submit');

// Group C (flows): signed-in re-consent (decision 33) and the phone move on every web surface (decision 38).
// The renew page itself is open (it is where the new text is accepted); the patient's phone move is behind the gate (B-N3).
Route::prefix('app')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'auth-page', 'can:'.PermissionKeys::SECURITY_MANAGE_OWN, 'throttle:api'])
    ->name('app.')->group(function (): void {
        Route::get('consent/renew', [ConsentController::class, 'showRenew'])->name('consent.renew');
        Route::post('consent/renew', [ConsentController::class, 'submitRenew'])->name('consent.renew.submit');
    });
foreach (['app', 'console', 'admin'] as $s) {
    Route::prefix($s)->middleware(['auth', 'device-session', 'surface:'.$s, 'idle', ...($s === 'app' ? ['consent-current'] : []), 'auth-page', 'can:'.PermissionKeys::SECURITY_MANAGE_OWN])
        ->name($s.'.')->group(function () use ($s): void {
            Route::post('settings/phone', [PhoneMoveController::class, 'start'])->middleware(['step_up', 'throttle:otp_send'])->defaults('surface', $s)->name('settings.phone');
            Route::post('settings/phone/cancel', [PhoneMoveController::class, 'cancel'])->middleware('throttle:api')->defaults('surface', $s)->name('settings.phone.cancel');
            Route::post('settings/phone/{change}/confirm', [PhoneMoveController::class, 'confirm'])->whereUuid('change')->middleware('throttle:otp_verify')->defaults('surface', $s)->name('settings.phone.confirm');
        });
}

// WP-08 group A (people): profiles, families, invitations and caregivers of the patient website (plan-WP-08 Routes).
// `person:<scope>` is the only binding of {person} (404 without the scope); consent-current stands before the permission.
Route::prefix('app')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page'])
    ->name('app.')->whereUuid(['person'])->group(function (): void {
        $profile = 'can:'.AccountPermissions::PROFILE;

        Route::get('account', [ProfileController::class, 'own'])->middleware([$profile, 'throttle:api', 'person:profile'])->name('account');
        Route::get('account/preferences', [PreferencesController::class, 'show'])->middleware([$profile, 'throttle:api', 'person:profile'])->name('account.preferences');
        Route::get('people/{person}', [ProfileController::class, 'show'])->middleware([$profile, 'throttle:api', 'person:profile'])->name('people.show');
        Route::put('people/{person}/profile', [ProfileController::class, 'update'])->middleware([$profile, 'throttle:api', 'person:manage,act_for'])->name('people.profile');
        // The NID tries are counted inside SaveIdentity (`nid_save`): an address alone is no try (decision 7).
        Route::put('people/{person}/identity', [ProfileController::class, 'saveIdentity'])->middleware([$profile, 'throttle:api', 'person:manage', 'step_up'])->name('people.identity');
        Route::get('people/{person}/identity', [ProfileController::class, 'showIdentity'])->middleware([$profile, 'throttle:api', 'person:manage'])->name('people.identity.show');

        Route::middleware([$profile, 'throttle:api', 'person:manage'])->whereUuid(['allergy', 'condition'])->group(function (): void {
            Route::post('people/{person}/allergies', [HealthRowsController::class, 'addAllergy'])->name('people.allergies.store');
            Route::put('people/{person}/allergies/{allergy}', [HealthRowsController::class, 'updateAllergy'])->name('people.allergies.update');
            Route::delete('people/{person}/allergies/{allergy}', [HealthRowsController::class, 'removeAllergy'])->name('people.allergies.destroy');
            Route::post('people/{person}/conditions', [HealthRowsController::class, 'addCondition'])->name('people.conditions.store');
            Route::put('people/{person}/conditions/{condition}', [HealthRowsController::class, 'updateCondition'])->name('people.conditions.update');
            Route::delete('people/{person}/conditions/{condition}', [HealthRowsController::class, 'removeCondition'])->name('people.conditions.destroy');
        });

        Route::middleware(['can:'.AccountPermissions::FAMILY, 'throttle:api'])->group(function (): void {
            Route::get('family', [FamilyController::class, 'index'])->name('family');
            Route::post('family', [FamilyController::class, 'store'])->name('family.store');
        });
        // Inviting asks a step-up and counts on `invites`; the SMS of each invitee phone is counted inside the Action (decision 14).
        Route::middleware(['can:'.AccountPermissions::FAMILY])->whereUuid(['group', 'invitation', 'member'])->group(function (): void {
            Route::get('family/invite', [InvitationController::class, 'create'])->middleware('throttle:api')->name('family.invite');
            Route::post('family/invitations', [InvitationController::class, 'store'])->middleware(['step_up', 'throttle:invites'])->name('family.invitations.first');
            Route::post('family/{group}/invitations', [InvitationController::class, 'store'])->middleware(['step_up', 'throttle:invites'])->name('family.invitations.store');
            Route::delete('family/{group}/invitations/{invitation}', [InvitationController::class, 'destroy'])->middleware('throttle:api')->name('family.invitations.destroy');
            Route::delete('family/{group}/members/{member}', [FamilyController::class, 'removeMember'])->middleware('throttle:api')->name('family.members.destroy');
            Route::post('family/{group}/holder', [FamilyController::class, 'transfer'])->middleware(['step_up', 'throttle:api'])->name('family.holder');
        });
        Route::middleware([$profile, 'throttle:api'])->whereUuid('invitation')->group(function (): void {
            Route::get('invitations', [InvitationController::class, 'index'])->name('invitations');
            Route::post('invitations/{invitation}/accept', [InvitationController::class, 'accept'])->name('invitations.accept');
            Route::post('invitations/{invitation}/decline', [InvitationController::class, 'decline'])->name('invitations.decline');
        });
        Route::middleware(['can:'.AccountPermissions::CAREGIVERS])->whereUuid(['link', 'invitation'])->group(function (): void {
            Route::get('caregivers', [CaregiverController::class, 'index'])->middleware('throttle:api')->name('caregivers');
            Route::get('people/{person}/caregivers/new', [CaregiverController::class, 'create'])->middleware(['throttle:api', 'person:manage'])->name('people.caregivers.create');
            Route::post('people/{person}/caregivers', [CaregiverController::class, 'store'])->middleware(['person:manage', 'step_up', 'throttle:invites'])->name('people.caregivers.store');
            Route::delete('people/{person}/caregiver-invitations/{invitation}', [CaregiverController::class, 'cancel'])->middleware(['throttle:api', 'person:manage'])->name('people.caregiver-invitations.destroy');
            // {link} is loaded and asked for by the Actions: the managing side, or for DELETE also the caregiver. Only
            // widening needs a step-up, so ChangeCaregiverScopes asks for it, not the route (decision 46).
            Route::get('caregiver-links/{link}', [CaregiverController::class, 'show'])->middleware('throttle:api')->name('caregiver-links.show');
            Route::put('caregiver-links/{link}', [CaregiverController::class, 'update'])->middleware('throttle:api')->name('caregiver-links.update');
            Route::delete('caregiver-links/{link}', [CaregiverController::class, 'destroy'])->middleware('throttle:api')->name('caregiver-links.destroy');
        });
        Route::middleware(['can:'.AccountPermissions::DEPENDANTS, 'throttle:api'])->whereUuid(['group', 'dependant'])->group(function (): void {
            Route::get('family/dependants/new', [DependantController::class, 'create'])->name('family.dependants.first');
            Route::post('family/dependants', [DependantController::class, 'store'])->name('family.dependants.first.store');
            Route::get('family/{group}/dependants/new', [DependantController::class, 'create'])->name('family.dependants.create');
            Route::post('family/{group}/dependants', [DependantController::class, 'store'])->name('family.dependants.store');
            // {dependant}, not {person}: the Action loads the person through the group, and asks PersonAccess itself.
            Route::delete('family/{group}/dependants/{dependant}', [DependantController::class, 'destroy'])->middleware('step_up')->name('family.dependants.destroy');
            Route::post('family/{group}/dependants/{dependant}/restore', [DependantController::class, 'restore'])->name('family.dependants.restore');
        });
    });

// Decision 10: the display choices of any signed-in account, one route a surface. The key every role holds for its own account is the gate.
foreach (['app', 'console', 'admin'] as $s) {
    Route::put($s.'/account/preferences', [PreferencesController::class, 'save'])
        ->middleware(['auth', 'device-session', 'surface:'.$s, 'idle', ...($s === 'app' ? ['consent-current'] : []), 'can:'.PermissionKeys::SECURITY_MANAGE_OWN, 'throttle:api'])
        ->defaults('surface', $s)->name($s.'.account.preferences.save');
}

// WP-08 group D2 (support number move, decision 37). The lost-number page of a guest: the code to the new number, its
// check, the form. The server sets the purpose of the code; the form needs the ticket the check put in the session.
Route::prefix('app/lost-number')->middleware(['guest-surface:app', 'auth-page', 'throttle:public'])->name('app.lost-number')->group(function (): void {
    Route::get('/', [LostNumberController::class, 'show']);
    Route::post('code', [LostNumberController::class, 'sendCode'])->middleware('throttle:otp_send')->name('.code');
    Route::post('verify', [LostNumberController::class, 'verify'])->middleware('throttle:otp_verify')->name('.verify');
    Route::post('change-number', [LostNumberController::class, 'changeNumber'])->name('.change-number');
    // `upload` counts before the photo is read: a picture inside every limit still costs the server its size.
    Route::post('/', [LostNumberController::class, 'submit'])->middleware('throttle:upload')->name('.submit');
});
// "This was not me": the owner's button (no consent-current: a take-over is stopped first, decision 24) and the link in the
// SMS to the old number, public by design like the freeze link: GET asks, POST (CSRF) objects. {move} is read by the
// controller among the caller's own requests (404 for any other).
Route::post('app/phone-moves/{move}/object', [NumberMoveObjectionController::class, 'object'])->whereUuid('move')
    ->middleware(['auth', 'device-session', 'surface:app', 'idle', 'can:'.AccountPermissions::PHONE_CHANGE, 'throttle:api'])->name('app.phone-moves.object');
Route::get('phone-move/object/{token}', [NumberMoveObjectionController::class, 'show'])->middleware(['auth-page', 'throttle:public'])->name('phone-move.object');
Route::post('phone-move/object/{token}', [NumberMoveObjectionController::class, 'confirm'])->middleware(['auth-page', 'throttle:public'])->name('phone-move.object.submit');
