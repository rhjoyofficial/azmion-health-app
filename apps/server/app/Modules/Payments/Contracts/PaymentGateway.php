<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

/**
 * A company that takes card and bKash payments for us (plan-WP-13 decision 2). Every method but the first three talks to it, so none of
 * them is ever called inside a transaction. No other class knows its smallest sum or its account in our books.
 */
interface PaymentGateway
{
    /** `payments.gateway`. */
    public function name(): string;

    /** The company takes no less than this. */
    public function minimumTaka(): int;

    /** Where its money stands in our books until it pays us. */
    public function clearingAccount(): string;

    /**
     * Opens a page for one attempt.
     *
     * @throws GatewayFailed no page: refused, unreadable, no answer, or an address that is not the company's
     */
    public function open(PaymentOrder $order): BankPage;

    /**
     * What the company says about our number: every try it knows, a valid one among them if there is one. An empty list: it does not know
     * the number.
     *
     * @param  string|null  $valId  the id of a validation, when a notice named one; it is only asked, never trusted
     * @return list<BankTry>
     *
     * @throws GatewayFailed no answer, or one that cannot be read: nothing is known, ask again
     */
    public function ask(string $tranId, ?string $valId = null): array;

    /** @throws GatewayFailed no answer: it may or may not have been made. Ask with refundState(), never send again */
    public function refund(RefundOrder $order): BankRefund;

    /** @throws GatewayFailed */
    public function refundState(RefundOrder $order): BankRefund;
}
