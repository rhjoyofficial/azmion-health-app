<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Ledger\OwnerBalances;

/** The wallet of one login: money of theirs that lies with us (plan-WP-13 decision 28). */
final class WalletBalance
{
    public function __construct(private readonly OwnerBalances $balances) {}

    /** What they may spend. */
    public function free(string $userId): int
    {
        return $this->balances->of(Postings::WALLET, $userId);
    }

    /** What is put aside for a payment that runs. */
    public function held(string $userId): int
    {
        return $this->balances->of(Postings::WALLET_HELD, $userId);
    }
}
