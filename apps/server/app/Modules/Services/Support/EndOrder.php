<?php

declare(strict_types=1);

namespace App\Modules\Services\Support;

use App\Core\Time\Clock;
use App\Modules\Services\Events\OrderEnded;
use App\Modules\Services\Models\ServiceOrder;
use Illuminate\Support\Facades\DB;

/**
 * The one place where an order ends without a delivery, whoever ends it. A paid one never ends without a word about its money: the share
 * that goes back is written in the same change, once, and the Payments module sends it (SettleSaleDebts). Nobody is asked here who may.
 */
final class EndOrder
{
    private const int ALL_BP = 10000;

    public function __construct(private readonly OrderMoves $moves, private readonly Clock $clock) {}

    /**
     * @param  ServiceOrder  $order  as OrderMoves::hold() gave it
     * @param  'cancelled'|'rejected'  $status
     * @param  'partner_declined'|'partner_silent'|'order_cancelled'|'prescription_stopped'  $reason  why money goes back
     * @param  string  $note  the word of the history, `services.event.<note>`
     */
    public function handle(ServiceOrder $order, string $status, string $reason, string $note, ?string $by = null, int $backBp = self::ALL_BP): void
    {
        $owed = $order->checkout_id === null ? [] : ['refund_bp' => $backBp, 'refund_reason' => $reason, 'refund_decided_at' => $this->clock->now()];
        // With the end the phone and the address go from the page of the partner.
        $hidden = $order->sent_at === null ? [] : ['contact_hidden_at' => $this->clock->now()];
        $this->moves->change($order, $status, ['status' => $status, ...$owed, ...$hidden], $note, $by);
        $id = $order->id;
        DB::afterCommit(static fn () => OrderEnded::dispatch($id));
    }
}
