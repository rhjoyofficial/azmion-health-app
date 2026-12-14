<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Api;

use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Support\ConsentPages;
use Illuminate\Http\JsonResponse;

/** GET /api/v1/consent-texts/current (spec/05 M02, public): the sign-up documents the app shows before register. */
final class ConsentTextsController
{
    public function __invoke(ConsentStatus $consent): JsonResponse
    {
        return response()->json(['data' => ConsentPages::documents($consent->current(app()->getLocale()))]);
    }
}
