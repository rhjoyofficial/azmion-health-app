<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Payments\Actions\Wallet\AskBankAboutWalletPayout;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Asks the bank about wallet money that is on its way to a card (plan-WP-13 decision 29). */
final class AskWalletPayoutJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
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

    public function handle(AskBankAboutWalletPayout $do): void
    {
        $do->handle($this->payoutId);
    }
}
