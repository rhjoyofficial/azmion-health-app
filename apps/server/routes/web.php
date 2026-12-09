<?php

use Illuminate\Support\Facades\Route;

Route::inertia('/', 'welcome')->name('home');

// Health lives only at /api/v1/health (routes/api.php): the web group starts a session on Valkey,
// so a Valkey outage would turn a web health route into a 500 before any check runs.

Route::middleware(['auth', 'verified'])->group(function () {
    Route::inertia('dashboard', 'dashboard')->name('dashboard');
});

require __DIR__.'/settings.php';
