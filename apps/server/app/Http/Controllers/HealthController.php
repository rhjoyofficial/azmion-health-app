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
     * Reuse the last results for a few seconds. The cache holds plain values only
     * (it never rebuilds objects). If the cache is down or holds something unexpected,
     * run the checks directly (the cache check will then show the failure).
     *
     * @return list<CheckResult>
     */
    private function results(HealthReport $report): array
    {
        try {
            // On a cache hit this is whatever the store holds, not what the closure returns.
            /** @var mixed $rows */
            $rows = Cache::remember(
                'health:report',
                config()->integer('health.cache_seconds'),
                fn (): array => array_map(
                    fn (CheckResult $result): array => $result->toCache(),
                    $report->run(),
                ),
            );

            if (! is_array($rows) || ! array_is_list($rows)) {
                return $report->run();
            }

            return array_map(CheckResult::fromCache(...), $rows);
        } catch (Throwable) {
            return $report->run();
        }
    }
}
