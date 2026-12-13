<?php

use App\Http\Controllers\HealthController;
use App\Http\Middleware\EnsureHealthAccess;
use Illuminate\Support\Facades\Route;

// Every API route lives under /api/v1 (apiPrefix in bootstrap/app.php, FR-FND-13).
// The starter kit's GET /user (it answered the whole model) is gone (plan-WP-07 R25); the /me routes come with
// the sign-in in the Foundation and Accounts route files.

Route::get('/health', HealthController::class)
    ->middleware(EnsureHealthAccess::class) // limits live inside, see the class
    ->name('api.health');
