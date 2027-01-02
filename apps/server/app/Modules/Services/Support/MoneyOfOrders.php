<?php

declare(strict_types=1);

namespace App\Modules\Services\Support;

use App\Modules\Payments\Support\RefundTracks;
use App\Modules\Services\Models\ServiceOrder;

/**
 * What the pages say about the money that goes back for an order. `refund_settled_at` says only that the money side has taken over, so
 * "sent" is said only when the refunds themselves have arrived.
 */
final readonly class MoneyOfOrders
{
    public function __construct(private RefundTracks $tracks) {}

    /**
     * @param  iterable<ServiceOrder>  $orders  the same question for one and for a page of them
     * @return array<string, 'on_its_way'|'sent'|null> by order; null: nothing goes back
     */
    public function of(iterable $orders): array
    {
        $owed = [];
        $states = [];
        foreach ($orders as $order) {
            $states[$order->id] = null;
            if (($order->refund_bp ?? 0) > 0 && $order->checkout_id !== null) {
                $owed[$order->id] = $order;
            }
        }
        $arrived = $owed === [] ? [] : $this->tracks->hasArrived(array_values(array_map(static fn (ServiceOrder $order): string => (string) $order->checkout_id, $owed)));
        foreach ($owed as $id => $order) {
            $states[$id] = match ($arrived[(string) $order->checkout_id] ?? null) {
                true => 'sent',
                false => 'on_its_way',
                // Not decided by the money side yet; or decided, and nothing came back (a "no", or all of it paid an open amount).
                null => $order->refund_settled_at === null ? 'on_its_way' : null,
            };
        }

        return $states;
    }
}
