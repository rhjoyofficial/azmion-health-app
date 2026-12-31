<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Contracts\Discount;
use App\Modules\Payments\Contracts\DiscountedBasket;
use App\Modules\Payments\Contracts\DiscountParts;
use App\Modules\Payments\Contracts\Discounts;
use App\Modules\Payments\Contracts\DiscountWish;
use App\Modules\Payments\Contracts\PurposeFacts;
use App\Modules\Payments\Models\Checkout;

/** Asks for the discounts of one basket. A dearer doctor and a due alone never cost less (plan-WP-14 decision 5), and
 * an order at a partner has the price of the partner: who would pay for a discount on it is not decided (plan-WP-22). */
final readonly class BasketDiscounts
{
    public function __construct(private Discounts $discounts) {}

    /** @throws PaymentProblem as Discounts::quote() */
    public function quote(string $payerId, string $purposeType, PurposeFacts $facts, string $moneyModel, DiscountWish $wish, ?string $basketId): Discount
    {
        return $facts->isDifference || $facts->sale !== null ? new Discount
            : $this->discounts->quote(new DiscountedBasket($basketId, $payerId, $facts->personId, $purposeType, PriceLines::listTaka($facts, $moneyModel), $facts->doctorId), $wish);
    }

    /** May this basket, whose money has come, have the discounts it was priced with? */
    public function areThere(Checkout $basket, PurposeFacts $facts): bool
    {
        return self::of($basket)->total() === 0 || $this->discounts->areThere(
            new DiscountedBasket($basket->id, $basket->payer_user_id, $basket->person_id, $basket->purpose_type, $basket->subtotal_taka, $facts->doctorId));
    }

    /** The discounts that stand on a basket. */
    public static function of(Checkout $basket): DiscountParts
    {
        return new DiscountParts($basket->perk_discount_taka + $basket->loyalty_discount_taka, $basket->coupon_discount_taka, $basket->token_discount_taka);
    }
}
