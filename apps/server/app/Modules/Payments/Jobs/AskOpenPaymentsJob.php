<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Payments\Support\CheckPlan;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Queue;

/**
 * Every minute: whoever is due is asked about at the bank (plan-WP-13 decision 12). It hands out no more than the workers get through
 * while the bank is slow, so a notice that comes now does not wait behind a long queue.
 */
final class AskOpenPaymentsJob implements ShouldQueue
{
    use Queueable;

    private const int WAITING_MAX = 40;

    public int $timeout = 55;

    public function __construct()
    {
        $this->onQueue(QueueName::Payments->value);
    }

    public function handle(CheckPlan $plan): void
    {
        $room = self::WAITING_MAX - Queue::size(QueueName::Payments->value);
        if ($room <= 0) {
            return;
        }
        foreach ($plan->takeDue($room) as $paymentId) {
            CheckPaymentJob::dispatch($paymentId);
        }
    }
}
