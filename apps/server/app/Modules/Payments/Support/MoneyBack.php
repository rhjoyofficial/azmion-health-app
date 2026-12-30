<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Contracts\DiscountParts;
use InvalidArgumentException;

/**
 * Where the money of one refund goes (plan-WP-13 decisions 22 and 23): open dues that are closed, money we still have to send, wallets,
 * and our discounts that end with it (plan-WP-14 decision 4).
 */
final readonly class MoneyBack
{
    /**
     * @param  array<string, int>  $dues  login that owes => taka
     * @param  array<string, int>  $wallets  login => taka
     */
    public function __construct(public array $dues = [], public int $owedTaka = 0, public array $wallets = [], public DiscountParts $discounts = new DiscountParts)
    {
        if (min([0, $owedTaka, ...array_values($dues), ...array_values($wallets)]) < 0) {
            throw new InvalidArgumentException('money that goes back is not negative');
        }
    }

    /** Money and discounts: the credit side of the entry. */
    public function total(): int
    {
        return array_sum($this->dues) + $this->owedTaka + array_sum($this->wallets) + $this->discounts->total();
    }
}
