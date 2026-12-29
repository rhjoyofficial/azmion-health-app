<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

/**
 * The only way to say "the patient gets a part back" outside of a cancel (plan-WP-13 "Interfaces"): WP-16 for "not enough service" and
 * "no consent", WP-17 for a consult that nobody signed. The door writes the debt on the booking; the money follows by itself.
 */
interface RefundDoor
{
    /**
     * Inside the caller's transaction. A debt that is there already stays as it is: nothing is owed twice, and a second call is no error.
     *
     * @param  int  $basisPoints  of the price, 1 to 10000
     * @param  string  $reason  a word of `bookings.refund_reason`: call_not_enough, consent_refused, call_not_started
     * @return bool this call wrote the debt
     */
    public function owe(string $bookingId, int $basisPoints, string $reason): bool;
}
