<?php

declare(strict_types=1);

use App\Modules\Calls\Http\Controllers\LiveKitHookController;
use Illuminate\Support\Facades\Route;

// The call server rings (plan-WP-16 decision 9). No session, no form token, nobody is signed in: the notice carries a signature over its
// own body, and it stands on the public list of RouteCoverageTest. Nothing it says is believed; it only makes us look.
Route::post('webhooks/livekit', [LiveKitHookController::class, 'store'])->middleware('throttle:webhook_calls')->name('webhooks.livekit');
