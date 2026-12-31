<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\AI\Actions\Drafts\ShowDrafts;
use App\Modules\AI\Http\Controllers\Console\WorkAiController;
use Illuminate\Support\Facades\Route;

// WP-20b, the AI in the workspace of a doctor. The keys say what a doctor may do at all; whose consult it is, is asked behind each.
Route::prefix('console/consults/{consult}/work/ai')->middleware(['auth', 'device-session', 'surface:console', 'idle', 'auth-page'])->name('console.consults.ai.')
    ->whereUuid(['consult', 'item'])->group(function (): void {
        Route::middleware(['can:'.ShowDrafts::PERMISSION, 'throttle:api'])->group(function (): void {
            Route::get('/', [WorkAiController::class, 'show'])->name('show');
            Route::get('transcript', [WorkAiController::class, 'talk'])->name('transcript');
        });
        Route::middleware(['can:'.ShowDrafts::EDIT, 'throttle:work_write'])->group(function (): void {
            Route::post('items/{item}/decision', [WorkAiController::class, 'decide'])->name('decide');
            Route::post('drafts/{kind}/again', [WorkAiController::class, 'again'])->whereIn('kind', ['soap', 'prescription', 'care_plan'])->middleware(Idempotency::class)->name('again');
        });
    });
