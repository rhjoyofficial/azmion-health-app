<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Modules\Perks\Http\Controllers\Api\InvitesController;
use App\Modules\Perks\Http\Controllers\Api\TokensController;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

// WP-14b below `api/v1`: the own login only, so no address names anybody. Codes and tokens are used with a payment (Payments/routes/api.php).
Route::middleware(['auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient', 'consent-current', 'auth-page', 'can:perks.rewards.use', 'throttle:api'])
    ->name('api.')->group(function (): void {
        Route::get('me/perks', [TokensController::class, 'show'])->name('me.perks.show');
        Route::get('me/reward-tokens/ledger', [TokensController::class, 'history'])->name('me.reward-tokens.ledger');
        Route::get('me/loyalty', [TokensController::class, 'steps'])->name('me.loyalty.show');
        Route::get('me/invite-code', [InvitesController::class, 'show'])->name('me.invite-code.show');
        Route::post('invites/redeem', [InvitesController::class, 'redeem'])->middleware(Idempotency::class)->name('invites.redeem');
    });
