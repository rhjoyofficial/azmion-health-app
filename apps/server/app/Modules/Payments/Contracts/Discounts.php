<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use App\Modules\Payments\Support\PaymentProblem;

/**
 * Steps, coupons and tokens, as the checkout sees them (plan-WP-14 decisions 1 to 5). The checkout decides when; the module of the perks
 * knows what, holds the rows and is the only one that writes them. Without that module nothing costs less (NoDiscounts).
 *
 * Every method but quote() runs inside the transaction of its caller, which holds the baskets (row 9 of the lock order).
 */
interface Discounts
{
    /**
     * Rows 9b and 9c: the coupons and the token lots that these baskets, or a new wish of this payer, can touch. Before the dues (10).
     *
     * @param  array<int, string>  $basketIds
     */
    public function lock(array $basketIds, ?string $payerId = null, ?DiscountWish $wish = null): void;

    /**
     * What it costs less for this payer now. What the basket itself has put aside counts as free. Reads only.
     *
     * @throws PaymentProblem a code that cannot be used (422, field `coupon`), with one answer for wrong, ended and switched off; coupons_paused (409); too_many_codes (429)
     */
    public function quote(DiscountedBasket $basket, DiscountWish $wish): Discount;

    /** What this basket has put aside now, as a wish: the page shows it again, and an attempt that asks for the same keeps its page. */
    public function wishOf(string $basketId): DiscountWish;

    /** An attempt starts: the coupon use and the tokens belong to this basket now. */
    public function putAside(string $basketId, Discount $discount): void;

    /** The attempt came to nothing. Does no harm when nothing was put aside. */
    public function letGo(string $basketId): void;

    /** The money came: may the basket have its discounts? Always while they are put aside; after that only by the rules of today. */
    public function areThere(DiscountedBasket $basket): bool;

    /** The basket is paid: what was put aside is used up. What was let go is taken again first (areThere() was asked under the same locks). */
    public function spend(string $basketId): void;

    /**
     * What came back of the discounts of these baskets until now; a basket without any is not in the answer. Reads only.
     *
     * @param  array<int, string>  $basketIds
     * @return array<string, array{shrunk: DiscountParts, returned: DiscountParts}> `shrunk`: by a pass to a cheaper doctor, the discount itself is smaller since
     */
    public function givenBack(array $basketIds): array;

    /**
     * A part of the discounts goes back. One cause counts once for each basket.
     *
     * @param  'rule'|'hand'|'pass'  $kind
     * @param  string|null  $refundId  the refund row of the same basket and cause, when money goes back too
     * @param  bool  $byPatient  the patient cancelled: tokens keep their old last day
     */
    public function giveBack(string $basketId, string $kind, string $causeRef, ?string $refundId, DiscountParts $parts, bool $byPatient): void;
}
