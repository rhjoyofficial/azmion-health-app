<?php

declare(strict_types=1);

namespace App\Core\Ledger;

use RuntimeException;

/**
 * The app refuses an entry before the database would (RT-01): wrong shape, unbalanced or mixed books.
 */
final class UnbalancedEntry extends RuntimeException
{
    public static function amountNotPositive(string $accountId, int $amount): self
    {
        return new self("A journal line must move a positive amount; got {$amount} on account {$accountId}.");
    }

    public static function tooFewLines(int $count): self
    {
        return new self("A journal entry needs at least 2 lines; got {$count}.");
    }

    public static function oneSided(): self
    {
        return new self('A journal entry needs at least one debit and one credit line.');
    }

    public static function totalsDiffer(int $debit, int $credit): self
    {
        return new self("Debit total {$debit} is not equal to credit total {$credit}.");
    }

    public static function tooLarge(): self
    {
        return new self('The entry total is larger than the ledger can hold.');
    }

    public static function mixedBooks(Book $entryBook, string $accountId, string $accountBook): self
    {
        return new self("Entry book {$entryBook->value} cannot post to account {$accountId} of book {$accountBook}.");
    }

    public static function reversalOnlyAsCorrection(): self
    {
        return new self('Only a correction entry may reverse another entry.');
    }
}
