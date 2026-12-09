<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Health\CheckResult;
use App\Core\Health\HealthReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * GET /health and GET /api/v1/health: is every service the server needs reachable?
 * 200 when all checks pass, 503 when any fails. Never shows error details (they go to the log).
 * Not public: EnsureHealthAccess guards it. The public liveness answer is /up.
 */
final class HealthController
{
    public function __invoke(HealthReport $report): JsonResponse
    {
        $results = $this->results($report);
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

    /**
     * Reuse the last results for a few seconds. If the cache itself is down,
     * run the checks directly (the cache check will then show the failure).
     *
     * @return list<CheckResult>
     */
    private function results(HealthReport $report): array
    {
        try {
            /** @var list<CheckResult> */
            return Cache::remember(
                'health:report',
                config()->integer('health.cache_seconds'),
                fn (): array => $report->run(),
            );
        } catch (Throwable) {
            return $report->run();
        }
    }
}
