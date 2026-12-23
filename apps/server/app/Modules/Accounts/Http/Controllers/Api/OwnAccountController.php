<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * POST /api/v1/profiles/{person}/move-to-own-account (plan-WP-08 decision 38). Part F3 fills it; until then 404.
 */
final class OwnAccountController
{
    public function start(): JsonResponse
    {
        throw new NotFoundHttpException;
    }
}
