<?php

declare(strict_types=1);

namespace App\Modules\Payments\Listeners;

use App\Modules\Payments\Jobs\LetGoOfOrderBasketsJob;
use App\Modules\Payments\Jobs\SettleSaleDebtsJob;
use App\Modules\Services\Events\OrderEnded;

/** An order at a partner is over: what lies in an open basket is free now, and what was paid goes back now, not at the next round. */
final class SettleEndedOrder
{
    public function handle(OrderEnded $event): void
    {
        LetGoOfOrderBasketsJob::dispatch($event->orderId);
        SettleSaleDebtsJob::dispatch($event->orderId);
    }
}
