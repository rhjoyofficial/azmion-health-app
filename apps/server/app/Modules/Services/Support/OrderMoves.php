<?php

declare(strict_types=1);

namespace App\Modules\Services\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Models\ServiceOrderEvent;
use Illuminate\Support\Facades\DB;

/**
 * Every change of an order at a partner: the row, its line in the history that the patient reads, and the audit row, in the
 * transaction of the caller. hold() first; whatever is decided about the order is decided on the row it gives back.
 */
final class OrderMoves
{
    /** Never into the log: whoever reads it has no business with where somebody lives. */
    private const array UNSAID = ['address_enc', 'visitor_name_enc', 'visitor_phone_enc'];

    public function __construct(private readonly AuditLogger $audit, private readonly Clock $clock) {}

    /** A row that is only locked does not stop the later one at REPEATABLE READ, so it is written without a change. */
    public function hold(string $orderId): ?ServiceOrder
    {
        DB::update('UPDATE service_orders SET updated_at = updated_at WHERE id = ?', [$orderId]);

        return ServiceOrder::query()->find($orderId);
    }

    /**
     * @param  string  $word  what happened, for the audit (`service_order.<word>`)
     * @param  array<string, mixed>  $values
     * @param  string|null  $note  a word for the history of the patient, never typed text; null: status and step say it all
     */
    public function change(ServiceOrder $order, string $word, array $values, ?string $note = null, ?string $by = null): void
    {
        $from = $order->status;
        $before = array_intersect_key($order->getAttributes(), array_diff_key($values, array_flip(self::UNSAID)));
        $order->forceFill($values)->save();
        ServiceOrderEvent::query()->create(['order_id' => $order->id, 'from_status' => $from, 'to_status' => $order->status, 'step' => $values['step'] ?? null,
            'by_user_id' => $by, 'note' => $note, 'at' => $this->clock->now()]);
        $this->audit->audit("service_order.{$word}", $order, $before, array_diff_key($values, array_flip(self::UNSAID)));
    }
}
