<?php

declare(strict_types=1);

namespace App\Core\Ledger;

use RuntimeException;

final class UnknownAccount extends RuntimeException
{
    public static function missing(string $accountId): self
    {
        return new self("Ledger account {$accountId} does not exist.");
    }

    public static function inactive(string $accountId, string $code): self
    {
        return new self("Ledger account {$accountId} ({$code}) is not active.");
    }

    public static function code(Book $book, string $code): self
    {
        return new self("No ledger account {$code} in book {$book->value} for that owner.");
    }
}
