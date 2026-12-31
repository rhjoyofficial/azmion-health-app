<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use InvalidArgumentException;

/** Taka of our own discounts, by who bears them in the books: a tier (`5100`), a coupon (`5105`), tokens (`5130`). */
final readonly class DiscountParts
{
    public function __construct(public int $tierTaka = 0, public int $couponTaka = 0, public int $tokenTaka = 0)
    {
        if (min($tierTaka, $couponTaka, $tokenTaka) < 0) {
            throw new InvalidArgumentException('a discount is not negative');
        }
    }

    public function total(): int
    {
        return $this->tierTaka + $this->couponTaka + $this->tokenTaka;
    }

    public function plus(self $more): self
    {
        return new self($this->tierTaka + $more->tierTaka, $this->couponTaka + $more->couponTaka, $this->tokenTaka + $more->tokenTaka);
    }

    /** What is left of it without $less; never below 0. */
    public function minus(self $less): self
    {
        return new self(max(0, $this->tierTaka - $less->tierTaka), max(0, $this->couponTaka - $less->couponTaka), max(0, $this->tokenTaka - $less->tokenTaka));
    }

    /** The first $taka of it, in the order in which discounts give way: tokens, coupon, tier. */
    public function first(int $taka): self
    {
        $token = min($taka, $this->tokenTaka);
        $coupon = min($taka - $token, $this->couponTaka);

        return new self(min($taka - $token - $coupon, $this->tierTaka), $coupon, $token);
    }
}
