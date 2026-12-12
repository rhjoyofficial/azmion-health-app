<?php

declare(strict_types=1);

use App\Core\Ledger\JournalLine;
use App\Core\Ledger\UnbalancedEntry;

const LEDGER_LINE_ACCOUNT = '01a26986-16a8-7014-a1f6-8302c8893abe';

it('keeps a positive amount on exactly one side', function (): void {
    $debit = JournalLine::debit(LEDGER_LINE_ACCOUNT, 400);
    $credit = JournalLine::credit(LEDGER_LINE_ACCOUNT, 500);

    expect([$debit->debit, $debit->credit, $debit->isDebit(), $debit->amount()])->toBe([400, 0, true, 400])
        ->and([$credit->debit, $credit->credit, $credit->isDebit(), $credit->amount()])->toBe([0, 500, false, 500]);
});

it('stores the account id in lower case so lock order matches PostgreSQL', function (): void {
    expect(JournalLine::debit(strtoupper(LEDGER_LINE_ACCOUNT), 1)->accountId)->toBe(LEDGER_LINE_ACCOUNT);
});

it('refuses a zero or negative amount on either side', function (string $side, int $amount): void {
    expect(fn () => JournalLine::{$side}(LEDGER_LINE_ACCOUNT, $amount))
        ->toThrow(UnbalancedEntry::class, "A journal line must move a positive amount; got {$amount}");
})->with([
    'debit zero' => ['debit', 0],
    'debit negative' => ['debit', -5],
    'credit zero' => ['credit', 0],
    'credit negative' => ['credit', -1],
    'credit most negative' => ['credit', PHP_INT_MIN],
]);
