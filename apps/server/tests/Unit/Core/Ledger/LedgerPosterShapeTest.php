<?php

declare(strict_types=1);

use App\Core\Ledger\Book;
use App\Core\Ledger\EntryKind;
use App\Core\Ledger\JournalLine;
use App\Core\Ledger\LedgerPoster;
use App\Core\Ledger\UnbalancedEntry;

/*
 * These refusals happen before LedgerPoster opens a transaction, so they run without a database
 * (this folder has none): if one ever reached the database, the test would fail on the missing connection.
 */

const LEDGER_SHAPE_A = '01a26986-16a8-7014-a1f6-8302c8893abe';
const LEDGER_SHAPE_B = '01a26986-16a8-7570-a1f6-8302c96d3372';

/** @param list<JournalLine> $lines */
function ledgerPostShape(array $lines): void
{
    app(LedgerPoster::class)->post(Book::MoneyBdt, EntryKind::CheckoutSettled, 'payment', LEDGER_SHAPE_A, $lines);
}

it('refuses an entry with no lines', function (): void {
    expect(fn () => ledgerPostShape([]))->toThrow(UnbalancedEntry::class, 'at least 2 lines; got 0');
});

it('refuses a single-line entry', function (): void {
    expect(fn () => ledgerPostShape([JournalLine::debit(LEDGER_SHAPE_A, 100)]))
        ->toThrow(UnbalancedEntry::class, 'at least 2 lines; got 1');
});

it('refuses an entry with only debits or only credits', function (string $side): void {
    expect(fn () => ledgerPostShape([JournalLine::{$side}(LEDGER_SHAPE_A, 100), JournalLine::{$side}(LEDGER_SHAPE_B, 100)]))
        ->toThrow(UnbalancedEntry::class, 'at least one debit and one credit');
})->with(['debit', 'credit']);

it('refuses an unbalanced entry, even by one taka', function (int $debit, int $credit): void {
    expect(fn () => ledgerPostShape([JournalLine::debit(LEDGER_SHAPE_A, $debit), JournalLine::credit(LEDGER_SHAPE_B, $credit)]))
        ->toThrow(UnbalancedEntry::class, "Debit total {$debit} is not equal to credit total {$credit}.");
})->with([
    'one taka short' => [500, 499],
    'one taka over' => [499, 500],
    'far apart' => [1, 1_000_000],
]);

it('refuses totals that would overflow instead of turning into a float', function (): void {
    expect(fn () => ledgerPostShape([
        JournalLine::debit(LEDGER_SHAPE_A, PHP_INT_MAX),
        JournalLine::debit(LEDGER_SHAPE_A, 1),
        JournalLine::credit(LEDGER_SHAPE_B, PHP_INT_MAX),
    ]))->toThrow(UnbalancedEntry::class, 'larger than the ledger can hold');
});

it('refuses a correction through post(): only reverse() may post one', function (): void {
    expect(fn () => app(LedgerPoster::class)->post(Book::MoneyBdt, EntryKind::Correction, 'x', LEDGER_SHAPE_A, [
        JournalLine::debit(LEDGER_SHAPE_A, 1), JournalLine::credit(LEDGER_SHAPE_B, 1),
    ]))->toThrow(InvalidArgumentException::class, 'reverse()');
});
