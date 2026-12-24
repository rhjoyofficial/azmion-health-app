<?php

declare(strict_types=1);

use App\Modules\Accounts\Http\Controllers\Web\AccessLogController;
use App\Modules\Accounts\Http\Controllers\Web\CaregiverController;
use App\Modules\Accounts\Http\Controllers\Web\ConsentController;
use App\Modules\Accounts\Http\Controllers\Web\ConsentsController;
use App\Modules\Accounts\Http\Controllers\Web\DataRightsController;
use App\Modules\Accounts\Http\Controllers\Web\DependantController;
use App\Modules\Accounts\Http\Controllers\Web\FamilyController;
use App\Modules\Accounts\Http\Controllers\Web\FreezeController;
use App\Modules\Accounts\Http\Controllers\Web\HealthRowsController;
use App\Modules\Accounts\Http\Controllers\Web\HiddenItemController;
use App\Modules\Accounts\Http\Controllers\Web\InvitationController;
use App\Modules\Accounts\Http\Controllers\Web\KeepAccountController;
use App\Modules\Accounts\Http\Controllers\Web\LostNumberController;
use App\Modules\Accounts\Http\Controllers\Web\NumberMoveObjectionController;
use App\Modules\Accounts\Http\Controllers\Web\OwnAccountController;
use App\Modules\Accounts\Http\Controllers\Web\PhoneMoveController;
use App\Modules\Accounts\Http\Controllers\Web\PickPersonController;
use App\Modules\Accounts\Http\Controllers\Web\PreferencesController;
use App\Modules\Accounts\Http\Controllers\Web\ProfileController;
use App\Modules\Accounts\Http\Controllers\Web\SharingController;
use App\Modules\Accounts\Http\Controllers\Web\SignUpController;
use App\Modules\Accounts\Http\Middleware\BackToList;
use App\Modules\Accounts\Http\Middleware\BindDataSubject;
use App\Modules\Accounts\Support\AccountPermissions;
use App\Modules\Accounts\Support\ConsentPermissions;
use App\Modules\Accounts\Support\DataRequests;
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
    // WP-08 group F (plan-WP-08 decision 51): the gate of a switched-off account, on the same second-step ticket.
    Route::get('sign-in/gates/keep-account', [KeepAccountController::class, 'show'])->middleware('throttle:public')->name('sign-in.gates.keep-account');
    Route::post('sign-in/gates/keep-account', [KeepAccountController::class, 'submit'])->middleware('throttle:second_step')->name('sign-in.gates.keep-account.submit');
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
        // Decision 2: for the picker and the bar only; the pick opens nothing.
        Route::post('people/{person}/pick', PickPersonController::class)->middleware([BackToList::FAMILY, $profile, 'throttle:api', 'person:profile'])->name('people.pick');
        Route::put('people/{person}/profile', [ProfileController::class, 'update'])->middleware([BackToList::FAMILY, $profile, 'throttle:api', 'person:manage,act_for'])->name('people.profile');
        // The NID tries are counted inside SaveIdentity (`nid_save`): an address alone is no try (decision 7).
        Route::put('people/{person}/identity', [ProfileController::class, 'saveIdentity'])->middleware([BackToList::FAMILY, $profile, 'throttle:api', 'person:manage', 'step_up'])->name('people.identity');
        Route::get('people/{person}/identity', [ProfileController::class, 'showIdentity'])->middleware([$profile, 'throttle:api', 'person:manage'])->name('people.identity.show');

        Route::middleware([BackToList::FAMILY, $profile, 'throttle:api', 'person:manage'])->whereUuid(['allergy', 'condition'])->group(function (): void {
            Route::post('people/{person}/allergies', [HealthRowsController::class, 'addAllergy'])->name('people.allergies.store');
            Route::put('people/{person}/allergies/{allergy}', [HealthRowsController::class, 'updateAllergy'])->middleware(BackToList::RECORD)->name('people.allergies.update');
            Route::delete('people/{person}/allergies/{allergy}', [HealthRowsController::class, 'removeAllergy'])->middleware(BackToList::RECORD)->name('people.allergies.destroy');
            Route::post('people/{person}/conditions', [HealthRowsController::class, 'addCondition'])->name('people.conditions.store');
            Route::put('people/{person}/conditions/{condition}', [HealthRowsController::class, 'updateCondition'])->middleware(BackToList::RECORD)->name('people.conditions.update');
            Route::delete('people/{person}/conditions/{condition}', [HealthRowsController::class, 'removeCondition'])->middleware(BackToList::RECORD)->name('people.conditions.destroy');
        });

        Route::middleware(['can:'.AccountPermissions::FAMILY, 'throttle:api'])->group(function (): void {
            Route::get('family', [FamilyController::class, 'index'])->name('family');
            Route::post('family', [FamilyController::class, 'store'])->name('family.store');
        });
        // A button in an old tab, on something that is gone meanwhile, goes back to its list and not to a bare 404 (BackToList).
        // Inviting asks a step-up; `invites` and the SMS of each invitee phone are counted inside the Action (decision 14, review L8).
        Route::middleware(['can:'.AccountPermissions::FAMILY])->whereUuid(['group', 'invitation', 'member'])->group(function (): void {
            Route::get('family/invite', [InvitationController::class, 'create'])->middleware('throttle:api')->name('family.invite');
            Route::post('family/invitations', [InvitationController::class, 'store'])->middleware(['step_up', 'throttle:api'])->name('family.invitations.first');
            Route::post('family/{group}/invitations', [InvitationController::class, 'store'])->middleware([BackToList::FAMILY, 'step_up', 'throttle:api'])->name('family.invitations.store');
            Route::delete('family/{group}/invitations/{invitation}', [InvitationController::class, 'destroy'])->middleware([BackToList::FAMILY, 'throttle:api'])->name('family.invitations.destroy');
            Route::delete('family/{group}/members/{member}', [FamilyController::class, 'removeMember'])->middleware([BackToList::FAMILY, 'throttle:api'])->name('family.members.destroy');
            Route::post('family/{group}/holder', [FamilyController::class, 'transfer'])->middleware([BackToList::FAMILY, 'step_up', 'throttle:api'])->name('family.holder');
        });
        Route::middleware([$profile, 'throttle:api'])->whereUuid('invitation')->group(function (): void {
            Route::get('invitations', [InvitationController::class, 'index'])->name('invitations');
            Route::post('invitations/{invitation}/accept', [InvitationController::class, 'accept'])->name('invitations.accept');
            Route::post('invitations/{invitation}/decline', [InvitationController::class, 'decline'])->name('invitations.decline');
            // Decision 38, the end of an own-account move: 404 without an open offer (StayOffer).
            Route::get('family/stay', [OwnAccountController::class, 'stay'])->name('family.stay');
            Route::post('family/stay', [OwnAccountController::class, 'join'])->name('family.stay.join');
        });
        Route::middleware(['can:'.AccountPermissions::CAREGIVERS])->whereUuid(['link', 'invitation'])->group(function (): void {
            Route::get('caregivers', [CaregiverController::class, 'index'])->middleware('throttle:api')->name('caregivers');
            Route::get('people/{person}/caregivers/new', [CaregiverController::class, 'create'])->middleware(['throttle:api', 'person:manage'])->name('people.caregivers.create');
            Route::post('people/{person}/caregivers', [CaregiverController::class, 'store'])->middleware(['person:manage', 'step_up', 'throttle:api'])->name('people.caregivers.store');
            Route::delete('people/{person}/caregiver-invitations/{invitation}', [CaregiverController::class, 'cancel'])->middleware(['throttle:api', 'person:manage'])->name('people.caregiver-invitations.destroy');
            // {link} is loaded and asked for by the Actions: the managing side, or for DELETE also the caregiver. Only
            // widening needs a step-up, so ChangeCaregiverScopes asks for it, not the route (decision 46).
            Route::get('caregiver-links/{link}', [CaregiverController::class, 'show'])->middleware('throttle:api')->name('caregiver-links.show');
            Route::put('caregiver-links/{link}', [CaregiverController::class, 'update'])->middleware([BackToList::CAREGIVERS, 'throttle:api'])->name('caregiver-links.update');
            Route::delete('caregiver-links/{link}', [CaregiverController::class, 'destroy'])->middleware([BackToList::CAREGIVERS, 'throttle:api'])->name('caregiver-links.destroy');
        });
        Route::middleware(['can:'.AccountPermissions::DEPENDANTS, 'throttle:api'])->whereUuid(['group', 'dependant'])->group(function (): void {
            Route::get('family/dependants/new', [DependantController::class, 'create'])->name('family.dependants.first');
            Route::post('family/dependants', [DependantController::class, 'store'])->name('family.dependants.first.store');
            Route::get('family/{group}/dependants/new', [DependantController::class, 'create'])->name('family.dependants.create');
            Route::post('family/{group}/dependants', [DependantController::class, 'store'])->middleware(BackToList::FAMILY)->name('family.dependants.store');
            // {dependant}, not {person}: the Action loads the person through the group, and asks PersonAccess itself.
            Route::delete('family/{group}/dependants/{dependant}', [DependantController::class, 'destroy'])->middleware([BackToList::FAMILY, 'step_up'])->name('family.dependants.destroy');
            Route::post('family/{group}/dependants/{dependant}/restore', [DependantController::class, 'restore'])->middleware(BackToList::FAMILY)->name('family.dependants.restore');
        });
        // Group F (decision 38), PA-92: `invites` and the SMS of the number are counted inside StartOwnAccountMove, like every invitation.
        Route::middleware(['can:'.AccountPermissions::DEPENDANTS, 'throttle:api', 'person:manage'])->group(function (): void {
            Route::get('people/{person}/own-account', [OwnAccountController::class, 'show'])->name('people.own-account');
            Route::post('people/{person}/own-account', [OwnAccountController::class, 'start'])->middleware('step_up')->name('people.own-account.start');
            // Any manager stops it, without a step-up (decision 38).
            Route::delete('people/{person}/own-account/{invitation}', [OwnAccountController::class, 'cancel'])->whereUuid('invitation')->name('people.own-account.cancel');
        });
    });

// WP-08 group C (consent): the consents of a person (plan-WP-08 decisions 24, 28 and 50). No `consent-current` here:
// these routes stay reachable while the required consent is not current (decision 24, ConsentGateRoutesTest).
Route::prefix('app')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'auth-page'])
    ->name('app.')->whereUuid(['person'])->group(function (): void {
        Route::get('people/{person}/consents', [ConsentsController::class, 'index'])
            ->middleware(['can:'.ConsentPermissions::HISTORY, 'throttle:api', 'person:manage'])->name('people.consents');
        // A dependant's consent given again by a family manager (decision 50); the own person is sent to WP-07's page.
        Route::middleware(['can:'.ConsentPermissions::GIVE_FOR_DEPENDANT, 'throttle:api', 'person:manage'])->group(function (): void {
            Route::get('people/{person}/consents/renew', [ConsentsController::class, 'showRenew'])->name('people.consents.renew');
            Route::post('people/{person}/consents/renew', [ConsentsController::class, 'submitRenew'])->name('people.consents.renew.submit');
        });
        // "Read the text" of a row: any signed-in patient-side account; patient texts that are or were published only.
        Route::get('consent-texts/{doc}', [ConsentsController::class, 'text'])->whereUuid('doc')
            ->middleware(['can:'.ConsentPermissions::HISTORY, 'throttle:api'])->name('consent-texts.show');
        // Tick 1 asks its step-up and the cool-off in WithdrawConsent: tick 2 on the same route needs neither.
        Route::post('people/{person}/consents/{key}/withdraw', [ConsentsController::class, 'withdraw'])->where('key', '[a-z_]{1,64}')
            ->middleware(['can:'.ConsentPermissions::MANAGE_OWN, 'throttle:api', 'person:manage'])->name('people.consents.withdraw');
        Route::put('people/{person}/ai-listening', [ConsentsController::class, 'aiListening'])
            ->middleware(['can:'.ConsentPermissions::AI_LISTENING, 'throttle:api', 'person:manage'])->name('people.ai-listening');
    });
// The optional tick given back (review of group C, L2). Not on the list of decision 24, so it waits behind the gate.
Route::prefix('app')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page', 'can:'.ConsentPermissions::MANAGE_OWN, 'throttle:api', 'person:manage'])
    ->name('app.')->whereUuid(['person'])->group(function (): void {
        Route::get('people/{person}/consents/optional', [ConsentsController::class, 'showOptional'])->name('people.consents.optional');
        Route::post('people/{person}/consents/optional', [ConsentsController::class, 'submitOptional'])->name('people.consents.optional.submit');
    });

// WP-08 group B (access): sharing, hidden items and "who opened my record" (plan-WP-08 decisions 17, 18, 20). All of it under
// `manage`: a caregiver or an adult with a share gets 404. Showing an item again asks for a
// step-up; of the saves only sharing more does, so SetSharing asks itself (decision 46).
Route::prefix('app')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'consent-current', 'auth-page'])
    ->name('app.')->whereUuid(['person'])->group(function (): void {
        Route::middleware(['can:'.AccountPermissions::CAREGIVERS, 'throttle:api', 'person:manage'])->group(function (): void {
            Route::get('people/{person}/sharing', [SharingController::class, 'show'])->name('people.sharing');
            Route::put('people/{person}/sharing', [SharingController::class, 'update'])->name('people.sharing.update');
            Route::post('people/{person}/hidden-items', [HiddenItemController::class, 'store'])->name('people.hidden-items.store');
            Route::delete('people/{person}/hidden-items/{rule}', [HiddenItemController::class, 'destroy'])->whereUuid('rule')->middleware('step_up')->name('people.hidden-items.destroy');
        });
        Route::get('account/access-log', AccessLogController::class)->middleware(['can:'.AccountPermissions::ACCESS_LOG, 'throttle:api', 'person:manage'])->name('account.access-log');
    });

// Decision 10: the display choices of any signed-in account, one route a surface. The key every role holds for its own account is the gate.
foreach (['app', 'console', 'admin'] as $s) {
    Route::put($s.'/account/preferences', [PreferencesController::class, 'save'])
        ->middleware(['auth', 'device-session', 'surface:'.$s, 'idle', ...($s === 'app' ? ['consent-current'] : []), 'can:'.PermissionKeys::SECURITY_MANAGE_OWN, 'throttle:api'])
        ->defaults('surface', $s)->name($s.'.account.preferences.save');
}

// WP-08 group D1 (rights): "My data rights" (plan-WP-08 decisions 29, 30 and 49). No `consent-current` on purpose
// (decision 24): these stay reachable after the required consent was withdrawn. An export and a deletion ask a step-up in
// the Action (a correction needs none, so the route cannot); a request is found only through its person (404).
// BindDataSubject, not `person:`: a dependant removed inside the restore window is reached here too (decision 49).
// A download is limited per file (`data_rights.export_max_downloads`), so it does not use up the requests of the day.
Route::prefix('app')->middleware(['auth', 'device-session', 'surface:app', 'idle', 'auth-page', 'can:'.DataRequests::ASK])
    ->name('app.')->whereUuid(['person', 'req'])->group(function (): void {
        Route::get('account/data-rights', [DataRightsController::class, 'index'])->middleware(['throttle:api', BindDataSubject::class])->name('account.data-rights');
        Route::post('people/{person}/data-requests', [DataRightsController::class, 'store'])->middleware(['throttle:exports', BindDataSubject::class])->name('people.data-requests.store');
        Route::post('data-requests/{req}/cancel', [DataRightsController::class, 'cancel'])->middleware('throttle:api')->name('data-requests.cancel');
        // Group F (decision 51): no step-up, as a cancel; KeepDependant asks `switched_off_record` itself (404 without it).
        Route::post('data-requests/{req}/keep', [DataRightsController::class, 'keep'])->middleware('throttle:api')->name('data-requests.keep');
        Route::get('data-requests/{req}/download', [DataRightsController::class, 'download'])->middleware('throttle:api')->name('data-requests.download');
    });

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
