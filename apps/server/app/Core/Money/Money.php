<?php

declare(strict_types=1);

namespace App\Core\Money;

/**
 * An amount of money in WHOLE taka (FR-PAY-08, BR-11): never poisha or fractions, never below zero.
 * Fits a PostgreSQL bigint `*_taka` column. Immutable: every operation returns a new Money.
 *
 * Rates are basis points (750 = 7.5%) and there is ONE rounding rule, half up, done with integers only.
 * A signed result (a balance that may go below zero) is a plain int from difference(), never a Money.
 */
final readonly class Money
{
    /** 10000 basis points = 100%. */
    public const int FULL_BP = 10_000;

    private function __construct(public int $taka) {}

    public static function of(int $taka): self
    {
        if ($taka < 0) {
            throw MoneyException::negative('An amount', $taka);
        }

        return new self($taka);
    }

    public static function zero(): self
    {
        return new self(0);
    }

    public static function sum(self ...$amounts): self
    {
        $total = self::zero();
        foreach ($amounts as $amount) {
            $total = $total->add($amount);
        }

        return $total;
    }

    public function add(self $other): self
    {
        if ($other->taka > PHP_INT_MAX - $this->taka) {
            throw MoneyException::overflow('Adding');
        }

        return new self($this->taka + $other->taka);
    }

    /** Refuses a result below zero; use difference() when a signed answer is what you need. */
    public function subtract(self $other): self
    {
        if ($other->taka > $this->taka) {
            throw MoneyException::negative('The result of subtracting', $this->taka - $other->taka);
        }

        return new self($this->taka - $other->taka);
    }

    /** This minus other as a signed int (a balance or a shortfall). Cannot overflow: both sides are 0..PHP_INT_MAX. */
    public function difference(self $other): int
    {
        return $this->taka - $other->taka;
    }

    /**
     * This amount times a rate in basis points, rounded half up to whole taka.
     * 499 at 750 bp = 37.425 = 37 (FR-PAY-08). A rate above 10000 bp (more than 100%) is allowed here;
     * split() is the one that caps it.
     */
    public function timesBasisPoints(int $basisPoints): self
    {
        if ($basisPoints < 0) {
            throw MoneyException::negative('A rate', $basisPoints);
        }

        // taka = whole * 10000 + part, so taka * bp / 10000 = whole * bp + part * bp / 10000.
        // whole * bp is exact; only the second term needs rounding, and part < 10000 keeps it small.
        $whole = intdiv($this->taka, self::FULL_BP);
        $part = $this->taka % self::FULL_BP;

        if ($basisPoints > 0 && $whole > intdiv(PHP_INT_MAX, $basisPoints)) {
            throw MoneyException::overflow('Applying a rate');
        }
        if ($basisPoints > intdiv(PHP_INT_MAX - self::FULL_BP, self::FULL_BP)) {
            throw MoneyException::overflow('Applying a rate');
        }

        $exact = $whole * $basisPoints;
        // Half up for a non-negative value: add half of the divisor, then divide down.
        $rounded = intdiv($part * $basisPoints + intdiv(self::FULL_BP, 2), self::FULL_BP);

        if ($rounded > PHP_INT_MAX - $exact) {
            throw MoneyException::overflow('Applying a rate');
        }

        return new self($exact + $rounded);
    }

    /**
     * Splits this total into a fee at the given rate and the rest. The fee is rounded once (half up)
     * and the rest is total minus fee, so fee + rest is always exactly the total.
     */
    public function split(int $feeBasisPoints): MoneySplit
    {
        if ($feeBasisPoints < 0 || $feeBasisPoints > self::FULL_BP) {
            throw MoneyException::rate($feeBasisPoints, self::FULL_BP);
        }

        $fee = $this->timesBasisPoints($feeBasisPoints);

        return new MoneySplit($fee, $this->subtract($fee));
    }

    public function isZero(): bool
    {
        return $this->taka === 0;
    }

    public function equals(self $other): bool
    {
        return $this->taka === $other->taka;
    }

    public function greaterThan(self $other): bool
    {
        return $this->taka > $other->taka;
    }

    public function lessThan(self $other): bool
    {
        return $this->taka < $other->taka;
    }
}
