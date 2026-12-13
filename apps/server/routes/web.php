<?php

use App\Http\Controllers\LocaleController;
use App\Http\Dev\DevRoutes;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'welcome')->name('home');

// Language toggle (plan-WP-06 decision 17): sets the `locale` cookie, CSRF from the web group.
Route::post('locale', LocaleController::class)->middleware('throttle:30,1')->name('locale.update');

// Health lives only at /api/v1/health (routes/api.php): the web group starts a session on Valkey,
// so a Valkey outage would turn a web health route into a 500 before any check runs.

Route::middleware(['auth', 'verified'])->group(function () {
    Route::inertia('dashboard', 'dashboard')->name('dashboard');
});

require __DIR__.'/settings.php';

// The UI kit gallery, only on a developer PC (three locks, plan-WP-06 R10).
DevRoutes::registerIfEnabled();
