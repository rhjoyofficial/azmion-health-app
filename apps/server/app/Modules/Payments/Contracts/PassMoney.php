<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use App\Models\User;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\StartedPayment;
use Carbon\CarbonImmutable;

/**
 * The money side of giving a patient to another doctor (plan-WP-13 decision 32). WP-19 calls it, Payments builds it. Only before the
 * consult, while the share of the first doctor waits.
 *
 * | what happens | WP-19 does | then |
 * |---|---|---|
 * | dearer, "I owe the difference" | one transaction: PassDeals::lock(), the yes, the booking moves | settle() in the same transaction |
 * | dearer, "I pay now" | nothing before | pay(), outside; the booking moves in PassDeals::accept() when the money is there |
 * | the same price or cheaper | one transaction: PassDeals::lock(), the booking moves | credit() in the same transaction |
 * | dearer, no, or the time is over | one transaction: PassDeals::lock(), writes how the offer ended | lapse() in the same transaction |
 *
 * A consult of the queue ("a doctor now") is paid by the hour: no doctor has a share of it, so it is never passed on. settle() and credit()
 * refuse it with `by_the_hour`; the patient goes back into the line instead.
 *
 * Every PaymentProblem that is thrown inside your transaction must take the whole transaction back with it: then the booking has not moved.
 */
interface PassMoney
{
    /**
     * For the page of the offer. Reads only, holds nothing, decides nothing: settle() and pay() ask again.
     *
     * Called by: WP-19, outside of a transaction.
     *
     * `wallet_taka`: what the wallet of this login would pay of it. `due_taka`: what would stay as a due. `why_not`: this consult cannot go to
     * another doctor at all, whatever the patient says; the same word as the PaymentProblem of settle() and credit().
     * `checked_until`: a payment for this difference is being looked at (the bank called it risky), and it is decided by then at the latest, in UTC.
     * Until it is null again the page asks for no money: pay() answers `being_checked`.
     *
     * @return array{old_taka: int, new_taka: int, difference_taka: int, wallet_taka: int, due_taka: int, due_allowed: bool, why_not: 'by_the_hour'|'share_released'|null, checked_until: CarbonImmutable|null}
     *
     * @throws \LogicException no such pass
     */
    public function offer(string $interventionId, User $payer): array;

    /**
     * A tap on "pay now". The wallet pays first if they want it, the bank the rest; the wallet alone settles it at once, and then
     * StartedPayment has no payment and no page.
     *
     * Called by: WP-19, OUTSIDE of any transaction and with no row held, because it asks the bank. It takes its own locks through
     * PassDeals::lock().
     *
     * After it returns nothing is decided, unless the wallet paid it all: the offer stays open until the money is there. Then the checkout calls PassDeals::accept(),
     * writes the entry and calls PassDeals::settled(). The offer ended while they were at the bank: the difference goes back alone, by
     * itself, the old booking stands.
     *
     * @param  int  $shownTaka  what the page said is left to pay by card or bKash
     * @param  bool  $insteadOfAnother  they were told that somebody else is paying this now, and pressed "pay instead"
     *
     * @throws PaymentProblem as StartPayment::handle(): `nothing_to_pay` (the offer is over), `price_changed`, `too_little_time`, `being_checked` (see offer()) and the others. Nothing has changed then
     */
    public function pay(string $interventionId, User $payer, bool $useWallet, int $shownTaka, bool $insteadOfAnother = false): StartedPayment;

    /**
     * Dearer, and they keep the difference: the wallet of this login pays what it can, the rest is a due of this login. A payment for it
     * that still runs is ended; if its money comes all the same, it goes back alone. Tells PassDeals::settled().
     *
     * Called by: WP-19, INSIDE the transaction in which it wrote the yes and moved the booking, with the rows 1 to 7 held
     * (PassDeals::lock($interventionId, $payer): with the login, because the wallet is read under it). It takes 9 to 15.
     *
     * @throws PaymentProblem 409 `due_not_allowed`: more than a person may owe, or dues are switched off. 409 `share_released`: the consult has been.
     *                        409 `by_the_hour`: a consult of the queue
     * @throws \InvalidArgumentException the new doctor is not dearer
     */
    public function settle(string $interventionId, User $payer): void;

    /**
     * The same price or cheaper: the share goes to the new doctor. What was paid and is owed above the new price goes back: the open due
     * of this booking first, the rest into the wallets that paid. Tells PassDeals::settled() only when there is a refund. Call it for the
     * same price too, otherwise the money stays with the first doctor.
     *
     * Called by: WP-19, INSIDE the transaction in which it moved the booking, with the rows 1 to 7 held (PassDeals::lock($interventionId)).
     * It takes 9 to 15.
     *
     * @throws PaymentProblem 409 `due_in_basket`: a due of this booking is being paid right now, try again when that is over.
     *                        409 `share_released`: the consult has been.
     *                        409 `by_the_hour`: a consult of the queue
     * @throws \InvalidArgumentException the new doctor is dearer
     */
    public function credit(string $interventionId): void;

    /**
     * The offer is over without a yes: they said no, the time ran out, or the booking ended. Ends its basket and gives the wallet part back.
     * Money that still comes from the bank goes back alone. Twice does no harm, and forgetting it costs only time: the sweep ends the
     * basket too, some minutes later.
     *
     * Called by: WP-19, INSIDE the transaction in which it wrote how the offer ended, with the rows 1 to 7 held. It takes 9, 10, 11 and 15.
     */
    public function lapse(string $interventionId): void;
}
