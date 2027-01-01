<?php

declare(strict_types=1);

use App\Modules\Accounts\Http\Controllers\Admin\AccountLookupController;
use App\Modules\Accounts\Http\Controllers\Admin\ConsentLogController;
use App\Modules\Accounts\Http\Controllers\Admin\ConsentTextController;
use App\Modules\Accounts\Http\Controllers\Admin\DataRequestController;
use App\Modules\Accounts\Http\Controllers\Admin\LegalHoldController;
use App\Modules\Accounts\Http\Controllers\Admin\PhoneMoveController;
use App\Modules\Accounts\Http\Controllers\Console\CorrectionController;
use App\Modules\Accounts\Policies\LegalHoldPolicy;
use App\Modules\Accounts\Support\ConsentPermissions;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Accounts\Support\MoveDeciders;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\Route;

// Accounts admin routes (plan-WP-08 Routes): loaded by the AccountsServiceProvider inside the web group (session, CSRF,
// SetLocale). Web routes of the admin panel only: there is no /api/v1/admin route. Every route is signed in on the admin
// surface and carries `can:<key>` and its limiter. Each group adds its routes in its own block.

// WP-08 group C (consent): AD-36, the consent texts (decision 25). Publishing also asks a fresh step-up.
Route::prefix('admin/consent-texts')->middleware(['auth', 'device-session', 'surface:admin', 'idle'])->name('admin.consent-texts.')
    ->whereUuid(['doc'])->where(['key' => '[a-z][a-z0-9_]{0,63}', 'version' => '[1-9][0-9]{0,5}'])->group(function (): void {
        $texts = 'can:'.ConsentPermissions::PUBLISH_TEXTS;

        Route::get('/', [ConsentTextController::class, 'index'])->middleware([$texts, 'throttle:api'])->defaults('surface', 'admin')->name('index');
        Route::post('/', [ConsentTextController::class, 'store'])->middleware([$texts, 'throttle:api'])->defaults('surface', 'admin')->name('store');
        Route::put('{doc}', [ConsentTextController::class, 'update'])->middleware([$texts, 'throttle:api'])->defaults('surface', 'admin')->name('update');
        Route::get('{key}/{version}', [ConsentTextController::class, 'show'])->middleware([$texts, 'throttle:api'])->defaults('surface', 'admin')->name('show');
        Route::post('{key}/{version}/publish', [ConsentTextController::class, 'publish'])->middleware([$texts, 'step_up', 'throttle:api'])->defaults('surface', 'admin')->name('publish');
    });

// WP-08 group C (consent): AD-57, the consent log (decision 28), with a key of its own: the one for the own history opens
// nothing here. Support\ConsentLogReader asks operations for a written reason.
Route::prefix('admin/consent-log')->middleware(['auth', 'device-session', 'surface:admin', 'idle'])->name('admin.consent-log.')
    ->where(['search' => '[A-Za-z0-9]{1,64}'])->group(function (): void {
        $log = 'can:'.ConsentPermissions::LOG;

        Route::get('/', [ConsentLogController::class, 'index'])->middleware([$log, 'throttle:api'])->defaults('surface', 'admin')->name('index');
        Route::post('search', [ConsentLogController::class, 'search'])->middleware([$log, 'throttle:patient_lookup'])->defaults('surface', 'admin')->name('search');
        Route::get('searches/{search}', [ConsentLogController::class, 'show'])->middleware([$log, 'throttle:api'])->defaults('surface', 'admin')->name('searches.show');
    });

// WP-08 group D1 (rights): AD-23, the data rights queue (decision 35). {req} is read by the controller: 404 for a request
// the reader does not reach (DataRightsRequestPolicy). No route starts the end of a deletion:
// only the job does (decision 51).
Route::prefix('admin/data-requests')->middleware(['auth', 'device-session', 'surface:admin', 'idle'])->name('admin.data-requests.')
    ->whereUuid(['req'])->group(function (): void {
        $process = ['can:'.DataRequests::PROCESS, 'throttle:api'];

        Route::get('/', [DataRequestController::class, 'index'])->middleware($process)->defaults('surface', 'admin')->name('index');
        Route::post('/', [DataRequestController::class, 'store'])->middleware($process)->defaults('surface', 'admin')->name('store');
        Route::get('{req}', [DataRequestController::class, 'show'])->middleware($process)->defaults('surface', 'admin')->name('show');
        Route::patch('{req}', [DataRequestController::class, 'update'])->middleware($process)->defaults('surface', 'admin')->name('update');
        Route::get('{req}/history', [DataRequestController::class, 'history'])->middleware($process)->defaults('surface', 'admin')->name('history');
        // Group F (decision 33): admins only, a fresh step-up.
        $accept = ['can:'.DataRequests::ACCEPT_DELETION, 'throttle:api', 'step_up'];
        Route::post('{req}/accept-deletion', [DataRequestController::class, 'acceptDeletion'])->middleware($accept)->defaults('surface', 'admin')->name('accept-deletion');
        Route::post('{req}/notice-again', [DataRequestController::class, 'noticeAgain'])->middleware($accept)->defaults('surface', 'admin')->name('notice-again');
        Route::post('{req}/undo-accept', [DataRequestController::class, 'undoAccept'])->middleware($accept)->defaults('surface', 'admin')->name('undo-accept');
    });

// plan-WP-19 decision 27: the requests about papers this doctor signed. A second answer gets 409 `data_request_closed` from the locked row.
Route::prefix('console/corrections')->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page', 'can:'.DataRequests::PROCESS, 'throttle:api'])->name('console.corrections.')
    ->whereUuid(['req'])->group(function (): void {
        Route::get('/', [CorrectionController::class, 'index'])->name('index');
        Route::post('{req}', [CorrectionController::class, 'answer'])->middleware('throttle:work_write')->name('answer');
    });

// WP-08 group D1 (rights): legal holds (decision 34), admins only (LegalHoldPolicy). Both writes ask a fresh step-up.
Route::prefix('admin/legal-holds')->middleware(['auth', 'device-session', 'surface:admin', 'idle'])->name('admin.legal-holds.')
    ->whereUuid(['hold'])->group(function (): void {
        $manage = ['can:'.LegalHoldPolicy::KEY, 'throttle:api'];

        Route::get('/', [LegalHoldController::class, 'index'])->middleware($manage)->defaults('surface', 'admin')->name('index');
        Route::post('/', [LegalHoldController::class, 'store'])->middleware([...$manage, 'step_up'])->defaults('surface', 'admin')->name('store');
        Route::delete('{hold}', [LegalHoldController::class, 'destroy'])->middleware([...$manage, 'step_up'])->defaults('surface', 'admin')->name('destroy');
    });

// WP-08 group D2 (support): AD-09, the patient account look-up (decision 36). The search is a POST and leads to a GET
// under a short-lived id of the session; {user} is read by the controller, patient accounts only (404 for any other kind).
Route::prefix('admin/accounts')->middleware(['auth', 'device-session', 'surface:admin', 'idle'])->name('admin.accounts.')
    ->whereUuid(['user'])->group(function (): void {
        $lookup = 'can:'.AccountLookupController::KEY;

        Route::get('/', [AccountLookupController::class, 'index'])->middleware([$lookup, 'throttle:api'])->defaults('surface', 'admin')->name('index');
        Route::post('search', [AccountLookupController::class, 'search'])->middleware([$lookup, 'throttle:patient_lookup'])->defaults('surface', 'admin')->name('search');
        Route::get('lookups/{lookup}', [AccountLookupController::class, 'show'])->middleware([$lookup, 'throttle:api'])->defaults('surface', 'admin')->name('lookups.show');
        Route::get('lookups/{lookup}/history', [AccountLookupController::class, 'history'])->middleware([$lookup, 'throttle:patient_lookup'])->defaults('surface', 'admin')->name('lookups.history');
        Route::post('lookups/{lookup}/lock-for-return', [AccountLookupController::class, 'lockForReturn'])->middleware(['can:'.PermissionKeys::USERS_UNLOCK, 'throttle:api'])->defaults('surface', 'admin')->name('lookups.lock-for-return');
        Route::post('{user}/lock', [AccountLookupController::class, 'lock'])->middleware(['can:'.PermissionKeys::USERS_LOCK, 'throttle:api'])->defaults('surface', 'admin')->name('lock');
        Route::post('{user}/unlock', [AccountLookupController::class, 'unlock'])->middleware(['can:'.PermissionKeys::USERS_UNLOCK, 'throttle:api'])->defaults('surface', 'admin')->name('unlock');
        Route::post('{user}/sign-out-all', [AccountLookupController::class, 'signOutAll'])->middleware([$lookup, 'throttle:api'])->defaults('surface', 'admin')->name('sign-out-all');
    });

// WP-08 group D2 (support): the number moves of a lost SIM (decision 37). {move} is read by the controller, support requests
// only (404 for any other), and {evidence} through its request. Two people decide: the Actions hold every rule of that.
Route::prefix('admin/phone-moves')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'can:'.MoveDeciders::KEY, 'throttle:api'])->name('admin.phone-moves.')
    ->whereUuid(['move', 'evidence'])->group(function (): void {
        Route::get('/', [PhoneMoveController::class, 'index'])->defaults('surface', 'admin')->name('index');
        Route::get('{move}', [PhoneMoveController::class, 'show'])->defaults('surface', 'admin')->name('show');
        Route::get('{move}/evidence/{evidence}', [PhoneMoveController::class, 'evidence'])->defaults('surface', 'admin')->name('evidence');
        Route::post('{move}/numbers', [PhoneMoveController::class, 'numbers'])->defaults('surface', 'admin')->name('numbers');
        Route::post('{move}/warn', [PhoneMoveController::class, 'warn'])->defaults('surface', 'admin')->name('warn');
        Route::post('{move}/check', [PhoneMoveController::class, 'check'])->defaults('surface', 'admin')->name('check');
        Route::post('{move}/approve', [PhoneMoveController::class, 'approve'])->middleware('step_up')->defaults('surface', 'admin')->name('approve');
        Route::post('{move}/refuse', [PhoneMoveController::class, 'refuse'])->defaults('surface', 'admin')->name('refuse');
    });
