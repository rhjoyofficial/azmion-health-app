<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Payments\Actions\Wallet\SendWalletPayout;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Sends wallet money back to one card (plan-WP-13 decision 29). Twice does no harm: whoever comes second finds it sent. */
final class SendWalletPayoutJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $timeout = 55;

    /** A job that got lost holds back the next one no longer than this. */
    public int $uniqueFor = 120;

    public function __construct(public readonly string $payoutId)
    {
        $this->onQueue(QueueName::Payments->value);
    }

    public function uniqueId(): string
    {
        return $this->payoutId;
    }

    public function handle(SendWalletPayout $do): void
    {
        $do->handle($this->payoutId);
    }
}
