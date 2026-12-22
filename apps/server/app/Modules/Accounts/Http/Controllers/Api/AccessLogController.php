<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Api;

use App\Core\Http\ListQuery;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\AccessLogLists;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** `/me/access-log` and `/profiles/{id}/access-log` (spec/05 M01, plan-WP-08 decision 20): one person each. */
final class AccessLogController
{
    public function __invoke(Request $request, AccessLogLists $lists): JsonResponse
    {
        return $lists->forApi(BindPerson::person($request), ListQuery::from($request))->toResponse($request)->header('Cache-Control', 'no-store');
    }
}
