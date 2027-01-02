<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use InvalidArgumentException;

/** Something that a partner delivers and we sell for them (plan-WP-22 decision 19): who gets the money, and how much of it is ours. */
final readonly class SaleFacts
{
    private const int FULL_BP = 10000;

    /** @param int $commissionBp our part of the price; once paid, the one of that day */
    public function __construct(public string $partnerId, public int $commissionBp)
    {
        if ($commissionBp < 0 || $commissionBp > self::FULL_BP) {
            throw new InvalidArgumentException('our part of a sale is between nothing and all of it');
        }
    }

    /** The partner has what is left after our part, and our part is rounded down: no taka is lost, and none is taken twice. */
    public function partnerTaka(int $priceTaka): int
    {
        return $priceTaka - intdiv($priceTaka * $this->commissionBp, self::FULL_BP);
    }
}
