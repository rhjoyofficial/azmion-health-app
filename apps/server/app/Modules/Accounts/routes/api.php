<?php

declare(strict_types=1);

use App\Modules\Accounts\Http\Controllers\Api\AccessLogController;
use App\Modules\Accounts\Http\Controllers\Api\CaregiverLinksController;
use App\Modules\Accounts\Http\Controllers\Api\ConsentTextsController;
use App\Modules\Accounts\Http\Controllers\Api\FamiliesController;
use App\Modules\Accounts\Http\Controllers\Api\GateConsentController;
use App\Modules\Accounts\Http\Controllers\Api\HiddenItemsController;
use App\Modules\Accounts\Http\Controllers\Api\InvitationsController;
use App\Modules\Accounts\Http\Controllers\Api\PhoneMoveController;
use App\Modules\Accounts\Http\Controllers\Api\PreferencesController;
use App\Modules\Accounts\Http\Controllers\Api\ProfilesController;
use App\Modules\Accounts\Http\Controllers\Api\RegisterController;
use App\Modules\Accounts\Http\Controllers\Api\SharingController;
use App\Modules\Accounts\Support\AccountPermissions;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

// Accounts API routes (plan-WP-07): loaded by the AccountsServiceProvider under /api/v1 in the api group (bearer tokens only, R8).
// One owner per file; each group adds its routes in its own block.

// Group C (flows): sign-up and the re-consent gate of the patient app (decisions 33, 36). Public; the ticket rides in the body.
Route::post('auth/register', RegisterController::class)->middleware('throttle:second_step')->name('api.auth.register');
Route::post('auth/gates/consent', GateConsentController::class)->middleware('throttle:second_step')->name('api.auth.gates.consent');
Route::get('consent-texts/current', ConsentTextsController::class)->middleware('throttle:public')->name('api.consent-texts.current');

// Group C (flows): the phone move (decision 38): STEP on start; the app keeps the ticket. Behind the re-consent gate (B-N3).
Route::prefix('me/phone-change')->middleware(['auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient,app:doctor', 'consent-current', 'can:'.PermissionKeys::SECURITY_MANAGE_OWN])
    ->name('api.me.phone-change')->group(function (): void {
        Route::post('/', [PhoneMoveController::class, 'start'])->middleware(['step_up', 'throttle:otp_send']);
        Route::post('{change}/confirm', [PhoneMoveController::class, 'confirm'])->whereUuid('change')->middleware('throttle:otp_verify')->name('.confirm');
    });

// WP-08 group A (people): the patient app's twins (spec/05 M02). `/me` is the caller's own person, `/profiles/{person}` a
// person they manage or care for, bound under the scope the route names (404 without it).
Route::middleware(['auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient', 'consent-current'])
    ->name('api.')->whereUuid(['person'])->group(function (): void {
        $profile = 'can:'.AccountPermissions::PROFILE;

        Route::get('me', [ProfilesController::class, 'me'])->middleware([$profile, 'throttle:api', 'person:profile'])->name('me');
        Route::patch('me/profile', [ProfilesController::class, 'update'])->middleware([$profile, 'throttle:api', 'if-match', 'person:manage'])->name('me.profile');
        Route::get('profiles', [ProfilesController::class, 'index'])->middleware([$profile, 'throttle:api'])->name('profiles.index');
        Route::get('profiles/{person}', [ProfilesController::class, 'show'])->middleware([$profile, 'throttle:api', 'person:profile'])->name('profiles.show');
        Route::patch('profiles/{person}', [ProfilesController::class, 'update'])->middleware([$profile, 'throttle:api', 'if-match', 'person:manage,act_for'])->name('profiles.update');
        Route::post('profiles', [ProfilesController::class, 'store'])->middleware(['can:'.AccountPermissions::DEPENDANTS, 'throttle:api'])->name('profiles.store');
        Route::delete('profiles/{person}', [ProfilesController::class, 'destroy'])->middleware(['can:'.AccountPermissions::DEPENDANTS, 'throttle:api', 'person:manage', 'step_up'])->name('profiles.destroy');
        // {dependant}: a removed person is reached under `removed_record`, which RestoreDependant asks itself (decision 49).
        Route::post('profiles/{dependant}/restore', [ProfilesController::class, 'restore'])->whereUuid('dependant')->middleware(['can:'.AccountPermissions::DEPENDANTS, 'throttle:api'])->name('profiles.restore');

        Route::middleware(['can:'.AccountPermissions::FAMILY, 'throttle:api'])->group(function (): void {
            Route::get('families/mine', [FamiliesController::class, 'mine'])->name('families.mine');
            Route::post('families', [FamiliesController::class, 'store'])->name('families.store');
            Route::delete('families/{group}/members/{member}', [FamiliesController::class, 'removeMember'])->whereUuid(['group', 'member'])->name('families.members.destroy');
            Route::post('families/{group}/holder', [FamiliesController::class, 'transfer'])->whereUuid('group')->middleware('step_up')->name('families.holder');
        });
        Route::post('families/{group}/invitations', [InvitationsController::class, 'store'])->whereUuid('group')
            ->middleware(['can:'.AccountPermissions::FAMILY, 'step_up', 'throttle:api'])->name('families.invitations.store');
        Route::middleware([$profile, 'throttle:api'])->whereUuid('invitation')->group(function (): void {
            Route::post('family-invitations/{invitation}/accept', [InvitationsController::class, 'accept'])->name('family-invitations.accept');
            Route::post('family-invitations/{invitation}/decline', [InvitationsController::class, 'decline'])->name('family-invitations.decline');
        });
        Route::middleware(['can:'.AccountPermissions::CAREGIVERS])->group(function (): void {
            Route::post('profiles/{person}/caregiver-links', [CaregiverLinksController::class, 'store'])->middleware(['person:manage', 'step_up', 'throttle:api'])->name('profiles.caregiver-links.store');
            Route::patch('caregiver-links/{link}', [CaregiverLinksController::class, 'update'])->whereUuid('link')->middleware('throttle:api')->name('caregiver-links.update');
            Route::delete('caregiver-links/{link}', [CaregiverLinksController::class, 'destroy'])->whereUuid('link')->middleware('throttle:api')->name('caregiver-links.destroy');
        });
        // The invitee has no link yet, so the invitation's own guard decides (the number and the code, decision 14).
        Route::post('caregiver-links/{invitation}/accept', [CaregiverLinksController::class, 'accept'])->whereUuid('invitation')->middleware([$profile, 'throttle:api'])->name('caregiver-links.accept');
    });

// WP-08 group B (access): sharing, hidden items and "who opened my record" of the patient app (plan-WP-08 decisions 17, 18, 20).
Route::middleware(['auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient', 'consent-current'])
    ->name('api.')->whereUuid(['person'])->group(function (): void {
        Route::middleware(['can:'.AccountPermissions::CAREGIVERS, 'throttle:api'])->group(function (): void {
            Route::get('profiles/{person}/sharing', [SharingController::class, 'show'])->middleware('person:manage')->name('profiles.sharing');
            Route::put('profiles/{person}/sharing', [SharingController::class, 'update'])->middleware(['if-match', 'person:manage'])->name('profiles.sharing.update');
            Route::post('profiles/{person}/hidden-items', [HiddenItemsController::class, 'store'])->middleware('person:manage')->name('profiles.hidden-items.store');
            Route::delete('profiles/{person}/hidden-items/{rule}', [HiddenItemsController::class, 'destroy'])->whereUuid('rule')->middleware(['person:manage', 'step_up'])->name('profiles.hidden-items.destroy');
        });
        Route::middleware(['can:'.AccountPermissions::ACCESS_LOG, 'throttle:api', 'person:manage'])->group(function (): void {
            Route::get('me/access-log', AccessLogController::class)->name('me.access-log');
            Route::get('profiles/{person}/access-log', AccessLogController::class)->name('profiles.access-log');
        });
    });

// Decision 10: the display choices of any signed-in account, from both apps. The key every role holds for its own account is the gate.
Route::patch('me/preferences', PreferencesController::class)
    ->middleware(['auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient,app:doctor', 'consent-current', 'can:'.PermissionKeys::SECURITY_MANAGE_OWN, 'throttle:api'])
    ->name('api.me.preferences');
