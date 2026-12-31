<?php

declare(strict_types=1);

namespace App\Modules\Services\Jobs;

use App\Core\Time\Clock;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Support\EndOrder;
use App\Modules\Services\Support\OrderMoves;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Every minute: an order whose time to pay is over ends. Each has a transaction of its own and is read again in it, so a payment that came in between wins. */
final class EndUnpaidOrdersJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 500;

    public int $timeout = 55;

    public function handle(OrderMoves $moves, EndOrder $end, Clock $clock): void
    {
        $due = ServiceOrder::query()->where('status', 'requested')->whereNull('checkout_id')->where('pay_by', '<=', $clock->now())
            ->orderBy('pay_by')->limit(self::AT_ONCE)->pluck('id');
        foreach ($due as $id) {
            try {
                DB::transaction(function () use ($id, $moves, $end, $clock): void {
                    $order = $moves->hold($id);
                    if ($order?->status === 'requested' && $order->checkout_id === null && $order->pay_by?->lessThanOrEqualTo($clock->now())) {
                        $end->handle($order, 'cancelled', 'order_cancelled', 'not_paid');
                    }
                }, 3);
            } catch (Throwable $e) {
                // One that fails does not keep the others.
                report($e);
            }
        }
    }
}
