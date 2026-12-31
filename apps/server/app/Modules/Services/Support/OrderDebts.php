<?php

declare(strict_types=1);

namespace App\Modules\Services\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Modules\Payments\Contracts\SaleDebt;
use App\Modules\Payments\Contracts\SaleDebts;
use App\Modules\Services\Models\ServiceOrder;

/** What an order at a partner owes its patient, for the Payments module (plan-WP-22 decision 23). The debt is written where the order ends. */
final class OrderDebts implements SaleDebts
{
    public function __construct(private readonly OrderMoves $moves, private readonly AuditLogger $audit, private readonly Clock $clock) {}

    public function waiting(int $limit, ?string $after = null): array
    {
        return array_values(ServiceOrder::query()->whereNotNull('refund_bp')->whereNull('refund_settled_at')
            ->when($after !== null, static fn ($query) => $query->where('id', '>', $after))->orderBy('id')->limit($limit)->pluck('id')->map(strval(...))->all());
    }

    public function isAnyWaiting(array $orderIds): bool
    {
        return ServiceOrder::query()->whereKey($orderIds)->where('refund_bp', '>', 0)->whereNull('refund_settled_at')->exists();
    }

    public function lock(string $orderId): ?SaleDebt
    {
        $order = $this->moves->hold($orderId);
        if ($order === null || $order->refund_bp === null || $order->refund_reason === null || $order->checkout_id === null || $order->refund_settled_at !== null) {
            return null;
        }

        return new SaleDebt($order->id, $order->checkout_id, $order->partner_id, $order->total_taka, $order->partner_share_taka, $order->refund_bp, $order->refund_reason);
    }

    public function settled(string $orderId, int $partnerBackTaka): void
    {
        $order = ServiceOrder::query()->findOrFail($orderId);
        $done = ['partner_back_taka' => $partnerBackTaka, 'refund_settled_at' => $this->clock->now()];
        $order->forceFill($done)->save();
        $this->audit->audit('service_order.refund_settled', $order, [], $done);
    }
}
