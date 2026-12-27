<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

/** The debts that stand on bookings (plan-WP-12 decision 29, plan-WP-13 decision 21). The Booking module binds it; it owns the rows. */
interface BookingDebts
{
    /**
     * Decided and not settled, oldest first.
     *
     * @return list<string> booking ids
     */
    public function waiting(int $limit, ?string $after = null): array;

    /** Locks the booking (row 5 of the lock order) and reads its debt again. Null: no such booking. */
    public function lock(string $bookingId): ?BookingDebt;

    /** Stamps `refund_settled_at`. Only for a booking that lock() gave in this transaction. */
    public function settled(string $bookingId): void;
}
