<?php

use App\Http\Controllers\LocaleController;
use App\Http\Dev\DevMessageRoutes;
use App\Http\Dev\DevRoutes;
use Illuminate\Support\Facades\Route;

// The public website, `/` included, lives in the Web module's route files (plan-WP-10): no session, so not here.

// Language toggle (plan-WP-06 decision 17): sets the `locale` cookie, CSRF from the web group.
Route::post('locale', LocaleController::class)->middleware('throttle:30,1')->name('locale.update');

// Health lives only at /api/v1/health (routes/api.php): the web group starts a session on Valkey,
// so a Valkey outage would turn a web health route into a 500 before any check runs.

// Sign-in, the homes (/app, /console, /admin) and their settings pages live in the Foundation and Accounts route
// files (plan-WP-07 decision 2). The starter kit's dashboard, profile, password and passkey routes are gone.

// The UI kit gallery, only on a developer PC (three locks, plan-WP-06 R10).
DevRoutes::registerIfEnabled();

// The message log AD-61 with the sign-in codes, only on a developer PC in sample mode (four locks, plan-WP-07 R22).
DevMessageRoutes::registerIfEnabled();
