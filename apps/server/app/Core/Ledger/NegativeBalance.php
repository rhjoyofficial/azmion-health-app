<?php

declare(strict_types=1);

namespace App\Core\Ledger;

use RuntimeException;

/**
 * Posting would take an account below zero on its normal side, which only a few accounts may do
 * (LedgerPoster::MAY_GO_NEGATIVE). The database trigger refuses the same.
 */
final class NegativeBalance extends RuntimeException
{
    public static function on(string $accountId, string $code, int $newBalance): self
    {
        return new self("Account {$accountId} ({$code}) would go to {$newBalance}; it may not go below zero.");
    }
}
