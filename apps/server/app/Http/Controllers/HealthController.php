<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Health\HealthReport;
use Illuminate\Http\JsonResponse;

/**
 * GET /health and GET /api/v1/health: is every service the server needs reachable?
 * 200 when all checks pass, 503 when any fails. Never shows error details (they go to the log).
 */
final class HealthController
{
    public function __invoke(HealthReport $report): JsonResponse
    {
        $results = $report->run();
        $ok = HealthReport::allOk($results);

        $checks = [];
        foreach ($results as $result) {
            $checks[$result->name] = $result->toArray();
        }

        return response()
            ->json([
                'status' => $ok ? 'ok' : 'fail',
                'checks' => $checks,
                'version' => config()->string('app.version'),
            ], $ok ? 200 : 503)
            ->header('Cache-Control', 'no-store');
    }
}
