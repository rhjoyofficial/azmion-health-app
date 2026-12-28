<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Modules\Payments\Support\CheckPlan;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

/**
 * Every minute: whoever is due is asked about at the bank (plan-WP-13 decision 12). It fills the queue of payments up to a small number,
 * looks again four times a second, and fills it again as the workers get through, so a fast bank is asked as fast as it answers. With a
 * slow one the queue stays full and the run ends soon: a notice that comes now never waits behind more than these. With nothing due it ends
 * at once.
 *
 * One run at a time, from the moment it is queued until it is done, and on the queue of everybody: every worker of the payments is free to ask.
 */
final class AskOpenPaymentsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    private const int WAITING_MAX = 40;

    private const int RUN_SECONDS = 45;

    private const int PAUSE_MS = 250;

    /** Five seconds without room for one more: the bank is slow. */
    private const int FULL_LOOKS_MAX = 20;

    public int $timeout = 55;

    /** After a worker that died the next run comes no later than this. */
    public int $uniqueFor = 120;

    public function handle(CheckPlan $plan, Clock $clock): void
    {
        $plan->tellIfLate();
        $end = $clock->now()->addSeconds(self::RUN_SECONDS);
        $fullLooks = 0;
        while ($fullLooks < self::FULL_LOOKS_MAX && $clock->now()->lessThan($end)) {
            $room = self::WAITING_MAX - Queue::size(QueueName::Payments->value);
            if ($room > 0) {
                $due = $plan->takeDue($room);
                foreach ($due as $paymentId) {
                    CheckPaymentJob::dispatch($paymentId);
                }
                if (count($due) < $room) {
                    return;
                }
            }
            if ($room <= 0 && ! $plan->isAnyDue()) {
                return;
            }
            $fullLooks = $room > 0 ? 0 : $fullLooks + 1;
            Sleep::for(self::PAUSE_MS)->milliseconds();
        }
    }
}
