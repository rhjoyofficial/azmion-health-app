<?php

use App\Http\Controllers\HealthController;
use App\Http\Middleware\EnsureHealthAccess;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'welcome')->name('home');

Route::get('/health', HealthController::class)
    ->middleware(EnsureHealthAccess::class) // limits live inside, see the class
    ->name('health');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::inertia('dashboard', 'dashboard')->name('dashboard');
});

require __DIR__.'/settings.php';
