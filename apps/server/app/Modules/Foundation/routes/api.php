<?php

declare(strict_types=1);

use App\Modules\Foundation\Http\Controllers\Api\MyPermissionsController;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

// Foundation API routes (plan-WP-07): loaded by the FoundationServiceProvider under /api/v1 in the api group (bearer tokens only, R8).
// One owner per file; each group adds its routes in its own block.

// Group D (perms): spec/05 M01 GET /me/permissions (ANY signed-in app user).
// lead / group C: add EnsureTokenFresh after auth:sanctum once it exists (decision 28, R2).
Route::get('me/permissions', MyPermissionsController::class)
    ->middleware(['auth:sanctum', CheckForAnyAbility::class.':app:patient,app:doctor', 'can:'.PermissionKeys::MENUS_READ_OWN, 'throttle:api'])
    ->name('api.me.permissions');
