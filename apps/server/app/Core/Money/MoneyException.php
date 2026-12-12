<?php

declare(strict_types=1);

namespace App\Core\Money;

use DomainException;

/** A money operation that would break a money rule: a negative amount, a bad rate, or a number too big for bigint. */
final class MoneyException extends DomainException
{
    public static function negative(string $what, int $value): self
    {
        return new self("{$what} must not be below zero, got {$value}.");
    }

    public static function overflow(string $operation): self
    {
        return new self("{$operation} does not fit in a bigint of whole taka.");
    }

    public static function rate(int $basisPoints, int $max): self
    {
        return new self("A rate must be between 0 and {$max} basis points, got {$basisPoints}.");
    }
}
