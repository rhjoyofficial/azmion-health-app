<?php

declare(strict_types=1);

use App\Http\Dev\EnsureDevMessagesOpen;
use App\Http\Dev\MessageLogController;
use Illuminate\Support\Facades\Route;

// Registered only by App\Http\Dev\DevMessageRoutes::registerIfEnabled() (plan-WP-07 decision 8, R22): AD-61, the
// developer message log. Four locks, read again at request time by the guard and the controller. No sign-in.

Route::get('messages', MessageLogController::class)
    ->middleware([EnsureDevMessagesOpen::class, 'throttle:public'])
    ->defaults('surface', 'admin')
    ->name('messages');
