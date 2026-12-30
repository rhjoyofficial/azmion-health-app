<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use App\Models\User;

/**
 * The passes, seen from the money (plan-WP-13 decision 32). WP-19 binds it: it owns the rows of `booking_interventions` and moves the
 * booking. Until then NoPasses stands here, which knows none.
 *
 * Only Payments calls these methods. WP-19 calls PassMoney.
 */
interface PassDeals
{
    /**
     * The pass as it stands now. Null: no such pass (a cancel or a new time is none).
     *
     * Called by: the page of the offer, the checkout, every method of PassMoney. Inside and outside of a transaction; under lock() it must
     * read the rows as this transaction has them, so nothing may be kept from an earlier call. The checkout asks again after accept(): both
     * fees and our part are those frozen with the pass, not those of the booking, and $isOffered is false from then on.
     */
    public function find(string $interventionId): ?PassDeal;

    /**
     * May this login answer this pass (`payments.fee_difference.decide`, the person, the scope `payments`)? False: the caller answers 404.
     * It asks only, it refuses nothing and throws nothing.
     *
     * Called by: the checkout before a payment starts, and under lock() once more. Inside and outside of a transaction.
     */
    public function mayDecide(User $user, string $interventionId): bool;

    /**
     * Takes the rows 1 to 7 of the lock order: person, login, both slots, seat, booking, queue entry, consult. Each one is written without a
     * change, as in CheckoutPurpose::lock(): a row that is only locked does not stop the later one at REPEATABLE READ. The pass itself needs
     * no lock of its own, it is only written with the booking in hand.
     *
     * Called by: the checkout, first thing in its transaction, when a payment starts, when its money comes, and when finance decides about a
     * held one. No row is held before. It must not take rows 9 to 15, those are of Payments and come after it.
     *
     * @param  User|null  $payer  must still be signed in, otherwise it throws as StillSignedIn does. Null: the bank speaks, nobody is asked
     */
    public function lock(string $interventionId, ?User $payer = null): void;

    /**
     * The difference is paid. Writes the yes of the patient and moves the booking to the new doctor: its time, its new fee, our new part.
     *
     * Called by: the checkout only (the purpose `fee_difference`), inside its transaction, under lock() and with the baskets (row 9) held. It
     * must not call PassMoney: the money moves right after it, and settled() is told. For settle() and credit() WP-19 moves the booking
     * itself, so Payments does not call accept() there.
     *
     * It never refuses with an exception, because the bank may have the money already.
     *
     * @return bool true: the booking stands with the new doctor. False: too late, the offer was answered, has ended, or the booking is over;
     *              then nothing may have been changed. What Payments does with a no: the payment is recorded as `too_late`, the difference
     *              goes back alone to where it came from, the old booking and the share of the first doctor stand as they are, and settled()
     *              is not called. When the wallet pays it all, no money has moved yet: the tap is refused with `nothing_to_pay`
     */
    public function accept(string $interventionId): bool;

    /**
     * How the difference was settled, for `booking_interventions.settlement` and its three ids. Payments decides the word and calls this;
     * WP-19 writes it here and nowhere else.
     *
     * Called by: the checkout after accept() said yes, PassMoney::settle() and PassMoney::credit(). Always inside the transaction that moved
     * the money, after the entry in the books, once for each pass. Not called when credit() gave no refund: the same price, or only an open due that got
     * smaller. `settlement` stays empty then.
     *
     * @param  'wallet'|'paid_now'|'due'|'wallet_and_paid'|'wallet_and_due'|'wallet_credit'  $how
     * @param  string|null  $checkoutId  the basket of the difference: with `wallet`, `paid_now`, `wallet_and_paid`, `wallet_and_due`
     * @param  string|null  $dueId  with `due`, `wallet_and_due`
     * @param  string|null  $refundId  with `wallet_credit`: the first of the refunds, there is one for each basket that paid
     *
     * @throws \LogicException it is settled already; the whole transaction goes back
     */
    public function settled(string $interventionId, string $how, ?string $checkoutId = null, ?string $dueId = null, ?string $refundId = null): void;
}
