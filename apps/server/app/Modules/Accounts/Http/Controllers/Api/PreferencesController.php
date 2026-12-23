<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Api;

use App\Modules\Accounts\Actions\Profile\SavePreferences;
use App\Modules\Accounts\Http\Requests\PreferencesRequest;
use App\Modules\Accounts\Support\AccountPages;
use Illuminate\Http\JsonResponse;

/** PATCH /me/preferences of both apps (plan-WP-08 decision 10). `chosen` says which values the person picked. */
final class PreferencesController
{
    public function __invoke(PreferencesRequest $request, SavePreferences $save): JsonResponse
    {
        $user = AccountPages::user($request);
        $chosen = $save->handle($user, $request->choices());

        return response()->json([...$user->refresh()->only(['locale', 'digits', 'low_data_mode', 'large_text']), 'chosen' => $chosen]);
    }
}
