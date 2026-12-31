<?php

declare(strict_types=1);

use App\Modules\AI\Http\Controllers\Api\HelperTalksController;
use App\Modules\AI\Support\Helper\HelperPermissions;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

// The helper for the app of the patients, below `api/v1` (spec/05 M12, plan-WP-21 "Routes"). One press has its `client_key` in the body:
// a header that is missing would say no before the words of a danger were read.
Route::prefix('helper')->middleware(['auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient', 'consent-current', 'auth-page', 'can:'.HelperPermissions::USE, 'throttle:api'])
    ->name('api.helper.')->whereUuid('talk')->group(function (): void {
        Route::get('/', [HelperTalksController::class, 'start'])->name('start');
        Route::post('conversations', [HelperTalksController::class, 'open'])->name('talks.open');
        Route::get('conversations/{talk}', [HelperTalksController::class, 'show'])->name('talks.show');
        Route::post('conversations/{talk}/messages', [HelperTalksController::class, 'send'])->name('talks.send');
        Route::post('conversations/{talk}/send-to-doctor', [HelperTalksController::class, 'toDoctor'])->middleware('can:'.HelperPermissions::SEND)->name('talks.to-doctor');
        Route::post('conversations/{talk}/end', [HelperTalksController::class, 'end'])->name('talks.end');
    });
