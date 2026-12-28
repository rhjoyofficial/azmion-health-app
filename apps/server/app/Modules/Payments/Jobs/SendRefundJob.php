<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Payments\Actions\Refunds\SendRefund;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Sends one refund to the bank (plan-WP-13 decision 24). Twice does no harm: whoever comes second finds it sent. */
final class SendRefundJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $timeout = 55;

    /** A job that got lost holds back the next one no longer than this. */
    public int $uniqueFor = 120;

    public function __construct(public readonly string $refundId)
    {
        $this->onQueue(QueueName::Payments->value);
    }

    public function uniqueId(): string
    {
        return $this->refundId;
    }

    public function handle(SendRefund $do): void
    {
        $do->handle($this->refundId);
    }
}
