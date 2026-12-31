<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Foundation\Fraud\FraudRule;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Throwable;

/**
 * Asks each rule of the list of misuse once a night (plan-WP-25 decision 21, FR-FND-12). A rule that breaks is reported and the others still
 * run. A second run of the same night finds the open lines and adds no row. Each line is a small transaction of its own.
 */
final class FraudScanJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 2;

    /** @var list<int> */
    public array $backoff = [300, 900];

    public int $timeout = 300;

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(Container $app): void
    {
        /** @var iterable<FraudRule> $rules */
        $rules = $app->tagged(FraudRule::TAG);
        foreach ($rules as $rule) {
            try {
                $rule->look();
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
