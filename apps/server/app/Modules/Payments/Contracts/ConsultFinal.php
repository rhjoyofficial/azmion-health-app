<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

/**
 * A consult is over and somebody has said how it went (plan-WP-14 decision 6): from now on its money can become final, and what the payer
 * earns by it counts days later. Whoever writes `ended_at` and `service_outcome` last calls this, in the same transaction.
 */
interface ConsultFinal
{
    /**
     * As often as you like: one booking counts once. It never stops the caller: an error of ours is reported, and the end of the consult
     * stands. Only two transactions in each other's way go up, because then the whole transaction of the caller has to run again.
     */
    public function credit(string $bookingId): void;
}
