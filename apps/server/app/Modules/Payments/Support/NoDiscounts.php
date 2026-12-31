<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Contracts\Discount;
use App\Modules\Payments\Contracts\DiscountedBasket;
use App\Modules\Payments\Contracts\DiscountParts;
use App\Modules\Payments\Contracts\Discounts;
use App\Modules\Payments\Contracts\DiscountWish;
use LogicException;

/** While no module of perks is there: everything costs its list price. */
final class NoDiscounts implements Discounts
{
    public function lock(array $basketIds, ?string $payerId = null, ?DiscountWish $wish = null): void {}

    public function quote(DiscountedBasket $basket, DiscountWish $wish): Discount
    {
        return new Discount;
    }

    public function wishOf(string $basketId): DiscountWish
    {
        return new DiscountWish;
    }

    public function putAside(string $basketId, Discount $discount): void
    {
        if ($discount->total() > 0) {
            throw new LogicException('nobody here can put a discount aside');
        }
    }

    public function letGo(string $basketId): void {}

    public function areThere(DiscountedBasket $basket): bool
    {
        return true;
    }

    public function spend(string $basketId): void {}

    public function givenBack(array $basketIds): array
    {
        return [];
    }

    public function giveBack(string $basketId, string $kind, string $causeRef, ?string $refundId, DiscountParts $parts, bool $byPatient): void
    {
        if ($parts->total() > 0) {
            throw new LogicException('nobody here can give a discount back');
        }
    }
}
