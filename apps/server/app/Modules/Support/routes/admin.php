<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Support\Http\Controllers\Admin\MessageLogController;
use App\Modules\Support\Http\Controllers\Admin\MessageTextController;
use App\Modules\Support\Http\Controllers\NoticeController;
use App\Modules\Support\Support\SupportPermissions;
use Illuminate\Support\Facades\Route;

// WP-15a: the notices of the login itself, the texts of our messages (AD-37) and the message log. A text is addressed by the id of
// one of its versions; publishing asks a fresh step-up, because every patient reads what it says.
Route::prefix('admin')->middleware(['auth', 'device-session', 'surface:admin', 'idle', 'auth-page'])->name('admin.')->whereUuid('text')->group(function (): void {
    Route::middleware(['can:'.SupportPermissions::NOTICES, 'throttle:api'])->name('notices.')->group(function (): void {
        Route::get('notices', [NoticeController::class, 'index'])->name('index');
        Route::post('notices/read', [NoticeController::class, 'read'])->name('read');
    });
    Route::prefix('message-texts')->name('message-texts.')->group(function (): void {
        $edit = ['can:'.SupportPermissions::TEXTS_EDIT, 'throttle:api'];
        $publish = ['can:'.SupportPermissions::TEXTS_PUBLISH, 'throttle:api', 'step_up', Idempotency::class];

        Route::get('/', [MessageTextController::class, 'index'])->middleware($edit)->name('index');
        Route::get('{text}', [MessageTextController::class, 'show'])->middleware($edit)->name('show');
        Route::post('{text}', [MessageTextController::class, 'save'])->middleware([...$edit, Idempotency::class])->name('save');
        Route::post('{text}/publish', [MessageTextController::class, 'publish'])->middleware($publish)->defaults('surface', 'admin')->name('publish');
        Route::post('{text}/restore', [MessageTextController::class, 'restore'])->middleware($publish)->defaults('surface', 'admin')->name('restore');
    });
    // A number is searched for by POST, so that it stands in no address and no log (as in the consent log).
    Route::prefix('message-log')->name('message-log.')->middleware('can:'.SupportPermissions::MESSAGE_LOG)->group(function (): void {
        Route::get('/', [MessageLogController::class, 'index'])->middleware('throttle:api')->name('index');
        Route::post('search', [MessageLogController::class, 'search'])->middleware('throttle:patient_lookup')->name('search');
    });
});
