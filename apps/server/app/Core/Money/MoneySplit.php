<?php

declare(strict_types=1);

namespace App\Core\Money;

/** The two parts of Money::split(): fee + rest is always the total. Built only by Money::split(). */
final readonly class MoneySplit
{
    public function __construct(
        public Money $fee,
        public Money $rest,
    ) {}

    public function total(): Money
    {
        return $this->fee->add($this->rest);
    }
}
