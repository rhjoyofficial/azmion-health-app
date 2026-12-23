<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use InvalidArgumentException;

/** The price in force for one kind of consult (plan-WP-11 decision 27): the fee row it comes from, whole taka, basis points. */
final readonly class FeeQuote
{
    public function __construct(
        public string $feeScheduleId,
        public int $feeTaka,
        public int $platformFeeBp,
    ) {
        if ($feeTaka < 0 || $platformFeeBp < 0 || $platformFeeBp > 10000) {
            throw new InvalidArgumentException('a fee is not negative and a platform fee is 0 to 10000 basis points');
        }
    }
}
