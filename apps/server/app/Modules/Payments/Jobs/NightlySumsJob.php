<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Modules\Payments\Actions\Bank\CompareSums;
use App\Modules\Payments\Enums\NightPart;
use App\Modules\Payments\Support\NightRuns;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Every night our own sums are held against each other (plan-WP-13 decision 42). It does not wait for the bank and asks nobody, so it has
 * the queue where a job may take 300 seconds. A check that failed leaves the run open: SweepMoneyJob starts it again.
 */
final class NightlySumsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** Longer than the job may run. */
    private const int BUSY_SECONDS = 330;

    public int $timeout = 300;

    public int $tries = 1;

    public int $uniqueFor = 600;

    public function __construct()
    {
        $this->onQueue(QueueName::Reports->value);
    }

    public function handle(NightRuns $runs, CompareSums $compare, Clock $clock): void
    {
        $night = $runs->tonight();
        if ($night !== null) {
            $runs->begin($night, NightPart::OWN_SUMS);
        }
        $run = $runs->take(NightPart::OWN_SUMS, self::BUSY_SECONDS);
        if ($run === null) {
            return;
        }
        $isWhole = $compare->handle();
        $runs->write($run, ['busy_until' => null, ...($isWhole ? ['finished_at' => $clock->now()] : [])]);
    }
}
