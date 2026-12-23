<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Api;

use App\Modules\Accounts\Actions\Moves\StartOwnAccountMove;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Http\Requests\OwnAccountRequest;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\Moves\PendingMove;
use App\Modules\Accounts\Support\PeopleLists;
use Illuminate\Http\JsonResponse;

/** POST /api/v1/profiles/{person}/move-to-own-account (plan-WP-08 decision 38): the same start as on the website. */
final class OwnAccountController
{
    public function start(OwnAccountRequest $request, StartOwnAccountMove $start, PendingMove $pending): JsonResponse
    {
        $move = $start->handle(AccountPages::user($request), BindPerson::person($request)->id, $request->phone());

        return response()->json([
            'id' => $move->id,
            'phone_masked' => '*******'.$move->phone_last3,
            'accept_from' => $pending->from($move),
            'expires_at' => PeopleLists::iso($move->expires_at),
        ], 201)->header('Cache-Control', 'no-store');
    }
}
