<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

/** The debts that stand on orders at a partner (plan-WP-22 decision 23). The Services module binds it; it owns the rows. */
interface SaleDebts
{
    /**
     * Decided and not settled, oldest first.
     *
     * @return list<string> order ids
     */
    public function waiting(int $limit, ?string $after = null): array;

    /**
     * Is a debt of one of these decided, for more than nothing, and not settled? Read without a lock.
     *
     * @param  list<string>  $orderIds
     */
    public function isAnyWaiting(array $orderIds): bool;

    /** Locks the order (the place of the booking in the lock order) and reads its debt again. Null: nothing is owed, or it is settled. */
    public function lock(string $orderId): ?SaleDebt;

    /** Stamps it. Only for an order that lock() gave in this transaction. $partnerBackTaka: what was taken from the partner. */
    public function settled(string $orderId, int $partnerBackTaka): void;
}
