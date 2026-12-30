<?php

declare(strict_types=1);

namespace App\Modules\Booking\Contracts;

use App\Models\User;

/**
 * Would money that goes back for this booking reach the own side of this login (plan-WP-13 decision 44)? Asked when the office wants to
 * give more than the rule. The Payments module binds it: it knows who paid, and it has the one rule about own sides.
 */
interface OwnMoney
{
    public function isOwn(User $user, string $bookingId): bool;

    /**
     * Every login that paid for this booking or for a due of it. "A doctor now" is never offered to a doctor on their side.
     *
     * @return list<string>
     */
    public function payersOf(string $bookingId): array;
}
