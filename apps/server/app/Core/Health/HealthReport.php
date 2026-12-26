<?php

declare(strict_types=1);

namespace App\Core\Health;

use App\Core\Logging\ErrorText;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs every health check and times it. A failing check never stops the others.
 */
final readonly class HealthReport
{
    /**
     * @param  list<HealthCheck>  $checks
     */
    public function __construct(private array $checks) {}

    /**
     * @return list<CheckResult>
     */
    public function run(): array
    {
        $results = [];

        foreach ($this->checks as $check) {
            $started = hrtime(true);

            try {
                $check->run();
                $ok = true;
            } catch (Throwable $e) {
                $ok = false;
                Log::warning('Health check failed', [
                    'check' => $check->name(),
                    'error' => ErrorText::message($e),
                ]);
            }

            $results[] = new CheckResult(
                $check->name(),
                $ok,
                (int) round((hrtime(true) - $started) / 1_000_000),
            );
        }

        return $results;
    }

    /**
     * @param  list<CheckResult>  $results
     */
    public static function allOk(array $results): bool
    {
        foreach ($results as $result) {
            if (! $result->ok) {
                return false;
            }
        }

        return true;
    }
}
