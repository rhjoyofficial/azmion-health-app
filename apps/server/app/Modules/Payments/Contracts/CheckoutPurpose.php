<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use App\Models\User;

/**
 * What a basket pays for (plan-WP-13 "Interfaces"). The module that sells it implements this and tags the class with TAG; the checkout
 * knows no booking, no package and no order.
 *
 * lock() comes first, inside the transaction of the checkout; everything else is asked under these locks, or without any for a page.
 */
interface CheckoutPurpose
{
    public const string TAG = 'payments.checkout_purposes';

    /** `checkouts.purpose_type`. */
    public function type(): string;

    /**
     * May this login pay for it, and has everything been said that must be said before a payment starts? A no is the 404 of an unknown
     * id, or a refusal with its own words.
     */
    public function assertPayable(User $payer, string $purposeId): void;

    /** May this login pay for it? Only the right is asked; nothing is refused. */
    public function mayPay(User $payer, string $purposeId): bool;

    /** The number the buyer knows it by, for a paper; null: it has none. */
    public function number(string $purposeId): ?string;

    /**
     * Takes the rows 1 to 7 of the lock order (person, login, slot, seat, booking, queue entry, consult) that this purpose has.
     *
     * @param  User|null  $payer  the login that pays now; it must still be signed in. Null: the bank speaks, nobody is asked
     */
    public function lock(string $purposeId, ?User $payer = null): void;

    /** What it is and costs, read again. It does not refuse: PurposeFacts::$wanted says whether a payment may start. */
    public function facts(string $purposeId): PurposeFacts;

    /** The basket is good: give what was paid for. It never refuses: the answer says what became of it. */
    public function confirm(string $purposeId, string $checkoutId, ?User $payer = null): PurposeAnswer;
}
