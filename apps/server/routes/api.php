<?php

use App\Http\Controllers\HealthController;
use App\Http\Middleware\EnsureHealthAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Every API route lives under /api/v1 (apiPrefix in bootstrap/app.php, FR-FND-13).

Route::get('/health', HealthController::class)
    ->middleware(EnsureHealthAccess::class) // limits live inside, see the class
    ->name('api.health');

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');
