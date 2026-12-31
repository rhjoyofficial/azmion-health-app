<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Contracts\DiscountParts;
use InvalidArgumentException;
use LogicException;

/**
 * The arithmetic of a refund (plan-WP-13 decisions 20 to 22), without a database: how much, what of it the doctor gives back, and from
 * which basket. Whole taka, half up.
 */
final class RefundParts
{
    private const int FULL_BP = 10000;

    /**
     * A debt of a rule. After it the consult costs the patient their price (without our discounts) without $bp of it. What they paid for it and got back before, and
     * what they still owe for it, may not be more than that; the rest goes back.
     *
     * @return array{base: int, back: int} the base of this refund, and what goes back (an open due is closed first, see split())
     */
    public static function ofRule(int $priceTaka, int $bp, int $paidNetTaka, int $owedTaka): array
    {
        $base = self::share($priceTaka, $bp, self::FULL_BP);

        return ['base' => $base, 'back' => max(0, $paidNetTaka + $owedTaka - ($priceTaka - $base))];
    }

    /**
     * What the doctor gives back now. It runs on the base of all refunds of the booking so far, so three thirds make exactly one whole.
     *
     * @param  int  $baseTaka  the running base, this refund included
     * @param  int  $takenTaka  what was taken from the doctor before
     */
    public static function doctorPart(int $shareTaka, int $baseTaka, int $priceTaka, int $takenTaka): int
    {
        return $priceTaka === 0 ? 0 : max(0, self::share($shareTaka, min($baseTaka, $priceTaka), $priceTaka) - $takenTaka);
    }

    /**
     * Shares the money out over the baskets in which it was paid, one after the other, from each the card part first.
     *
     * @param  bool  $toCard  the way it was paid; false: all of it into the wallet
     * @param  list<PaidBasket>  $baskets
     * @return list<RefundPart>
     */
    public static function overBaskets(int $taka, bool $toCard, array $baskets): array
    {
        $parts = [];
        foreach ($baskets as $basket) {
            $amount = min($taka, $basket->roomTaka);
            if ($amount <= 0) {
                continue;
            }
            $card = $basket->paymentId === null ? 0 : min($amount, $basket->cardLeftTaka);
            $parts[] = new RefundPart($basket->checkoutId, $basket->payerId, $card === 0 ? null : $basket->paymentId, $amount, $card, $toCard ? $card : 0);
            $taka -= $amount;
        }

        return $taka === 0 ? $parts : throw new LogicException("{$taka} taka have no payment to go back to");
    }

    /** The same part of each of our discounts, half up. */
    public static function discountShare(DiscountParts $of, int $part, int $whole): DiscountParts
    {
        return new DiscountParts(self::share($of->tierTaka, $part, $whole), self::share($of->couponTaka, $part, $whole), self::share($of->tokenTaka, $part, $whole));
    }

    /** $amount x $part / $whole, half up. */
    public static function share(int $amount, int $part, int $whole): int
    {
        if ($amount < 0 || $part < 0 || $whole <= 0) {
            throw new InvalidArgumentException('a share of something is not negative');
        }

        return intdiv(2 * $amount * $part + $whole, 2 * $whole);
    }
}
