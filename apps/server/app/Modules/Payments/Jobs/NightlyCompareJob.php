<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Payments\Actions\Bank\AskRefundsBatch;
use App\Modules\Payments\Actions\Bank\CompareBatch;
use App\Modules\Payments\Enums\NightPart;
use App\Modules\Payments\Support\NightRuns;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Every night the bank is asked about our payments (plan-WP-13 decision 42). One job is one small batch; the next one goes to the end of
 * the queue, so a patient who pays at night waits for one batch at most. SweepMoneyJob starts it again when a night stands still.
 */
final class NightlyCompareJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $timeout = 60;

    /** Never tried again by the queue: the place is kept, and the sweep goes on from there. */
    public int $tries = 1;

    public int $uniqueFor = 600;

    /** @param string|null $night a day of before (YYYY-MM-DD, Dhaka), after a backup was put back; null: tonight, when it is time */
    public function __construct(public readonly ?string $night = null)
    {
        $this->onQueue(QueueName::Payments->value);
    }

    public function uniqueId(): string
    {
        return $this->night ?? 'tonight';
    }

    public function handle(NightRuns $runs, CompareBatch $payments, AskRefundsBatch $refunds): void
    {
        $night = $this->night ?? $runs->tonight();
        if ($night !== null) {
            $runs->begin($night);
        }
        $run = $runs->take();
        if ($run !== null && ($run->part === NightPart::Refunds->value ? $refunds : $payments)->handle($run)) {
            self::dispatch($this->night);
        }
    }
}
