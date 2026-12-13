<?php

declare(strict_types=1);

namespace App\Core\Ledger;

/**
 * One line handed to LedgerPoster: a positive whole amount on exactly one side of one account.
 * The unit is the entry book's unit (whole taka or whole tokens), never a fraction.
 */
final readonly class JournalLine
{
    private function __construct(
        public string $accountId,
        public int $debit,
        public int $credit,
    ) {}

    public static function debit(string $accountId, int $amount): self
    {
        self::assertPositive($accountId, $amount);

        return new self(strtolower($accountId), $amount, 0);
    }

    public static function credit(string $accountId, int $amount): self
    {
        self::assertPositive($accountId, $amount);

        return new self(strtolower($accountId), 0, $amount);
    }

    public function amount(): int
    {
        return $this->debit + $this->credit;
    }

    public function isDebit(): bool
    {
        return $this->debit > 0;
    }

    private static function assertPositive(string $accountId, int $amount): void
    {
        if ($amount <= 0) {
            throw UnbalancedEntry::amountNotPositive($accountId, $amount);
        }
    }
}
