<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Api;

use App\Modules\Foundation\Support\CodeProblem;
use Illuminate\Http\JsonResponse;

/**
 * POST /api/v1/auth/gates/keep-account (patient app): the gate of a switched-off account (plan-WP-08 decision 51). Part F1
 * fills it; until then no ticket is good here.
 */
final class GateKeepAccountController
{
    public function __invoke(): JsonResponse
    {
        throw CodeProblem::ticketInvalid();
    }
}
