<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Modules\Payments\Actions\Refunds\SettleSaleDebts;
use App\Modules\Payments\Contracts\SaleDebts;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * What an order at a partner owes becomes a refund (plan-WP-22 decision 23): right after the order ended, for that one, and every five
 * minutes for all that still wait. Twice does no harm: the order says when it is settled.
 */
final class SettleSaleDebtsJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 200;

    public int $timeout = 55;

    /** @param string|null $orderId null: every order whose debt waits */
    public function __construct(public readonly ?string $orderId = null) {}

    public function handle(SettleSaleDebts $settle, SaleDebts $sales): void
    {
        if ($this->orderId !== null) {
            $settle->handle($this->orderId);

            return;
        }
        $after = null;
        do {
            $waiting = $sales->waiting(self::AT_ONCE, $after);
            foreach ($waiting as $orderId) {
                try {
                    $settle->handle($orderId);
                } catch (Throwable $e) {
                    // One debt that fails does not keep the money of the others.
                    report($e);
                }
                $after = $orderId;
            }
        } while (count($waiting) === self::AT_ONCE);
    }
}
