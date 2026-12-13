<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Controllers\Api;

use App\Core\Auth\Contracts\PermissionLookup;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * GET /api/v1/me/permissions (spec/05 M01, plan-WP-07 decision 34): the permission keys of the signed-in app user,
 * for the menus. Display only: every route still checks on the server.
 */
final class MyPermissionsController
{
    public function __invoke(Request $request, PermissionLookup $permissions): JsonResponse
    {
        $user = $request->user();
        // R8: bearer tokens only. A session user reaches Sanctum's guard as a TransientToken, which passes every
        // ability check; this route answers only a real personal access token.
        if (! $user instanceof User) {
            abort(401);
        }
        /** @var mixed $token Sanctum types it as the token model; at run time it can be a TransientToken. */
        $token = $user->currentAccessToken();
        if (! $token instanceof PersonalAccessToken) {
            abort(401);
        }

        return new JsonResponse(['data' => ['permissions' => $permissions->permissionsFor($user)]]);
    }
}
