<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use InvalidArgumentException;

/** Where the money of one refund goes (plan-WP-13 decisions 22 and 23): open dues that are closed, money we still have to send, wallets. */
final readonly class MoneyBack
{
    /**
     * @param  array<string, int>  $dues  login that owes => taka
     * @param  array<string, int>  $wallets  login => taka
     */
    public function __construct(public array $dues = [], public int $owedTaka = 0, public array $wallets = [])
    {
        if (min([0, $owedTaka, ...array_values($dues), ...array_values($wallets)]) < 0) {
            throw new InvalidArgumentException('money that goes back is not negative');
        }
    }

    public function total(): int
    {
        return array_sum($this->dues) + $this->owedTaka + array_sum($this->wallets);
    }
}
