<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Payments\Actions\Checkout\SettlePayment;
use App\Modules\Payments\Contracts\GatewayFailed;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Models\Payment;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Asks the bank about one payment and settles with its answer (plan-WP-13 decisions 8 and 9). The question goes out before any row is
 * held. No answer changes nothing. When it is asked again is the check plan of group A.
 */
final class CheckPaymentJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $timeout = 55;

    /** A job that got lost holds back the next one no longer than this. */
    public int $uniqueFor = 120;

    public function __construct(public readonly string $paymentId)
    {
        $this->onQueue(QueueName::Payments->value);
    }

    public function uniqueId(): string
    {
        return $this->paymentId;
    }

    public function handle(GatewayBinding $gateways, SettlePayment $settle): void
    {
        $payment = Payment::query()->find($this->paymentId);
        if ($payment === null) {
            return;
        }
        try {
            $tries = $gateways->for($payment->gateway)->ask($payment->tran_id);
        } catch (GatewayFailed) {
            return;
        }
        $settle->handle($payment->id, $tries);
    }
}
