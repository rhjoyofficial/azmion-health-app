<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Controllers\Api;

use App\Models\User;
use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Foundation\Http\Requests\LockAccountRequest;
use Illuminate\Http\JsonResponse;

/** POST /api/v1/admin/users/{id}/lock (spec/05 M01, decision 30, R16): OPS (patient side, partners) or ADM, with a reason. */
final class AdminUserController
{
    public function lock(LockAccountRequest $request, string $user, LockAccount $lock): JsonResponse
    {
        $actor = $request->user();
        if (! $actor instanceof User) {
            abort(401);
        }
        $lock->handle($actor, $user, (string) $request->input('reason'));

        return response()->json(['data' => ['id' => $user, 'status' => 'locked']]);
    }
}
