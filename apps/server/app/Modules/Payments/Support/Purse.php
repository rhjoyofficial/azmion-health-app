<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use InvalidArgumentException;
use LogicException;

/**
 * What a basket is paid with, handed out in the order of plan-WP-13 decision 17: the bank's money first, then the wallet's. The dues of
 * the basket take first, what is bought takes the rest; so one purse goes from entry to entry inside one transaction.
 */
final class Purse
{
    /**
     * @param  string  $cashAccount  where the bank's money stands: the clearing account of the payment company, or `2210` when a held
     *                               payment is released (its money was booked as owed)
     * @param  bool  $walletIsHeld  put aside before (P1), or still in the wallet: a basket without the bank, or one that was let go
     */
    public function __construct(
        public readonly string $payerId,
        private int $cashTaka,
        private int $walletTaka,
        private readonly string $cashAccount,
        private readonly bool $walletIsHeld,
    ) {
        if ($cashTaka < 0 || $walletTaka < 0) {
            throw new InvalidArgumentException('a purse holds no debt');
        }
    }

    /**
     * Takes $taka out.
     *
     * @return array<string, int> account code => taka; the wallet accounts are those of the payer
     */
    public function take(int $taka): array
    {
        $cash = min($this->cashTaka, $taka);
        $wallet = $taka - $cash;
        if ($taka < 0 || $wallet > $this->walletTaka) {
            throw new LogicException("a basket gives {$this->cashTaka} + {$this->walletTaka} taka, not {$taka}");
        }
        $this->cashTaka -= $cash;
        $this->walletTaka -= $wallet;

        return array_filter([$this->cashAccount => $cash, $this->walletIsHeld ? Postings::WALLET_HELD : Postings::WALLET => $wallet]);
    }

    /** What is still in it. */
    public function total(): int
    {
        return $this->cashTaka + $this->walletTaka;
    }

    public function isEmpty(): bool
    {
        return $this->total() === 0;
    }
}
