<?php

declare(strict_types=1);

namespace App\Core\Money;

/**
 * The two parts of Money::split(): fee + rest is always the total. The constructor is private, so parts that do
 * not add up cannot be built: the only way in is of(total, fee), which derives rest = total - fee (refusing a fee
 * above the total).
 */
final readonly class MoneySplit
{
    private function __construct(
        public Money $fee,
        public Money $rest,
    ) {}

    public static function of(Money $total, Money $fee): self
    {
        return new self($fee, $total->subtract($fee));
    }

    public function total(): Money
    {
        return $this->fee->add($this->rest);
    }
}
