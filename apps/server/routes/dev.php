<?php

declare(strict_types=1);

use App\Http\Dev\UiKitController;
use Illuminate\Support\Facades\Route;

// Registered only by App\Http\Dev\DevRoutes::registerIfEnabled() (three locks, plan-WP-06 R10).
// No Wayfinder helper is used for these URLs (R11): pages call them as plain strings.

Route::get('ui-kit', [UiKitController::class, 'index'])
    ->defaults('surface', 'admin')
    ->name('ui-kit');

Route::get('ui-kit/layouts/{layout}', [UiKitController::class, 'layout'])
    ->whereIn('layout', UiKitController::LAYOUTS)
    ->defaults('surface', 'admin')
    ->name('ui-kit.layout');

// The live validation form (group F): a real FormRequest, server messages in both languages.
Route::post('ui-kit/validate', [UiKitController::class, 'validate'])
    ->defaults('surface', 'admin')
    ->name('ui-kit.validate');
