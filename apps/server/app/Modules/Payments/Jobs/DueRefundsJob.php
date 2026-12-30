<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Modules\Payments\Support\RefundQueue;
use App\Modules\Payments\Support\WalletOut;
use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Every five minutes: what has to leave now, and what the bank has to be asked about now (plan-WP-13 decision 24). It is also the net for
 * a worker that died: a refund that nobody sent is due again, one that may have been sent is asked about. Wallet money on its way to a card
 * goes the same way (decision 29).
 */
final class DueRefundsJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 200;

    public int $timeout = 55;

    public function handle(RefundQueue $queue, WalletOut $wallets): void
    {
        $this->each($queue->toSend(...), static fn (string $id) => SendRefundJob::dispatch($id));
        $this->each($queue->toAsk(...), static fn (string $id) => AskRefundJob::dispatch($id));
        $this->each($wallets->toSend(...), static fn (string $id) => SendWalletPayoutJob::dispatch($id));
        $this->each($wallets->toAsk(...), static fn (string $id) => AskWalletPayoutJob::dispatch($id));
    }

    /**
     * @param  Closure(int, string|null): list<string>  $next
     * @param  Closure(string): mixed  $dispatch
     */
    private function each(Closure $next, Closure $dispatch): void
    {
        $after = null;
        do {
            $ids = $next(self::AT_ONCE, $after);
            foreach ($ids as $id) {
                try {
                    $dispatch($id);
                } catch (Throwable $e) {
                    // One refund that fails does not hold back the others.
                    report($e);
                }
                $after = $id;
            }
        } while (count($ids) === self::AT_ONCE);
    }
}
