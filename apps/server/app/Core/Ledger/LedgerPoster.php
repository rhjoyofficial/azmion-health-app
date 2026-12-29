<?php

declare(strict_types=1);

namespace App\Core\Ledger;

use App\Core\Ledger\Models\JournalEntry;
use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The only writer of the ledger (spec/01 section 6.1, spec/02 section 9; RT-01, RT-02, FR-PAY-08).
 *
 * One call = one balanced journal entry in one book, posted in one transaction together with the
 * balance rows it changes. Refuses a wrong entry before the database does; the database checks the
 * same again at commit. Called inside a caller's transaction it joins it (a savepoint), so a payment
 * row and its entry commit or fail together.
 */
final class LedgerPoster
{
    /**
     * Accounts allowed below zero (spec/02 ledger_balances). Same list as the database trigger. The bank account since
     * plan-WP-13 G6: the books do not know what was in it before they began.
     */
    public const array MAY_GO_NEGATIVE = ['1000-bank', '1100-gateway-clearing', '2110-doctor-payable-available'];

    public function __construct(
        private readonly Clock $clock,
        private readonly DatabaseManager $db,
    ) {}

    /**
     * @param  list<JournalLine>  $lines  in any order; amounts in the book's unit (whole taka or whole tokens)
     */
    public function post(
        Book $book,
        EntryKind $kind,
        string $sourceType,
        string $sourceId,
        array $lines,
        ?string $businessRef = null,
        ?string $memo = null,
        ?string $createdBy = null,
        ?CarbonImmutable $occurredAt = null,
    ): JournalEntry {
        if ($kind === EntryKind::Correction) {
            throw new InvalidArgumentException('A correction is posted with reverse(), which names the entry it fixes.');
        }

        return $this->write($book, $kind, $sourceType, $sourceId, $lines, $businessRef, $memo, $createdBy, $occurredAt, null);
    }

    /**
     * Finance fixes a posting mistake: a NEW correction entry with every line on the other side.
     * The original stays untouched, and each entry can be reversed only once (database unique key).
     * Refunds never use this (RT-02): a refund is its own entry posted with post().
     */
    public function reverse(string $entryId, ?string $memo = null, ?string $createdBy = null): JournalEntry
    {
        $original = JournalEntry::query()->with('lines')->findOrFail($entryId);

        $lines = [];
        foreach ($original->lines as $line) {
            $lines[] = $line->debit_amount > 0
                ? JournalLine::credit($line->account_id, $line->debit_amount)
                : JournalLine::debit($line->account_id, $line->credit_amount);
        }

        return $this->write(
            $original->book,
            EntryKind::Correction,
            'journal_entry',
            $original->id,
            $lines,
            $original->business_ref,
            $memo,
            $createdBy,
            null,
            $original->id,
        );
    }

    /** @param list<JournalLine> $lines */
    private function write(
        Book $book,
        EntryKind $kind,
        string $sourceType,
        string $sourceId,
        array $lines,
        ?string $businessRef,
        ?string $memo,
        ?string $createdBy,
        ?CarbonImmutable $occurredAt,
        ?string $reversesEntryId,
    ): JournalEntry {
        self::assertBalanced($lines);

        $now = $this->clock->now();
        $at = self::timestamp($occurredAt ?? $now);
        $entryId = (string) Str::uuid7();

        $this->db->connection()->transaction(function (ConnectionInterface $db) use (
            $book, $kind, $sourceType, $sourceId, $lines, $businessRef, $memo, $createdBy,
            $at, $reversesEntryId, $now, $entryId,
        ): void {
            $accounts = $this->loadAccounts($db, $book, $lines);

            // created_at is left to the database: a trigger stamps the transaction time (see the migration).
            $db->table('journal_entries')->insert([
                'id' => $entryId,
                'book' => $book->value,
                'kind' => $kind->value,
                'business_ref' => $businessRef,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'occurred_at' => $at,
                'memo' => $memo,
                'reverses_entry_id' => $reversesEntryId,
                'created_by' => $createdBy,
            ]);

            $db->table('journal_lines')->insert(array_map(static fn (JournalLine $line): array => [
                'id' => (string) Str::uuid7(),
                'entry_id' => $entryId,
                'account_id' => $line->accountId,
                'debit_amount' => $line->debit,
                'credit_amount' => $line->credit,
                'occurred_at' => $at,
            ], $lines));

            $this->applyToBalances($db, $accounts, $lines, $entryId, $now);
        });

        return JournalEntry::query()->findOrFail($entryId);
    }

    /**
     * The same rules the database trigger checks at commit, refused here first with a clear reason.
     *
     * @param  list<JournalLine>  $lines
     */
    private static function assertBalanced(array $lines): void
    {
        if (count($lines) < 2) {
            throw UnbalancedEntry::tooFewLines(count($lines));
        }

        $debit = 0;
        $credit = 0;
        foreach ($lines as $line) {
            $debit = self::add($debit, $line->debit);
            $credit = self::add($credit, $line->credit);
        }

        if ($debit === 0 || $credit === 0) {
            throw UnbalancedEntry::oneSided();
        }
        if ($debit !== $credit) {
            throw UnbalancedEntry::totalsDiffer($debit, $credit);
        }
    }

    /**
     * @param  list<JournalLine>  $lines
     * @return array<string, object{id: string, book: string, code: string, type: string, is_active: bool}>
     */
    private function loadAccounts(ConnectionInterface $db, Book $book, array $lines): array
    {
        $ids = self::sortedAccountIds($lines);
        foreach ($ids as $id) {
            if (! Str::isUuid($id)) {
                throw UnknownAccount::missing($id);
            }
        }

        /** @var array<string, object{id: string, book: string, code: string, type: string, is_active: bool}> $accounts */
        $accounts = $db->table('ledger_accounts')
            ->whereIn('id', $ids)
            ->get(['id', 'book', 'code', 'type', 'is_active'])
            ->keyBy('id')
            ->all();

        foreach ($ids as $id) {
            $account = $accounts[$id] ?? throw UnknownAccount::missing($id);
            if ($account->book !== $book->value) {
                throw UnbalancedEntry::mixedBooks($book, $id, $account->book);
            }
            if (! $account->is_active) {
                throw UnknownAccount::inactive($id, $account->code);
            }
        }

        return $accounts;
    }

    /**
     * Lock the balance rows in account-id order, so two postings on the same accounts wait for each
     * other instead of deadlocking, then add each account's change on its normal side.
     *
     * @param  array<string, object{id: string, book: string, code: string, type: string, is_active: bool}>  $accounts
     * @param  list<JournalLine>  $lines
     */
    private function applyToBalances(
        ConnectionInterface $db,
        array $accounts,
        array $lines,
        string $entryId,
        CarbonImmutable $now,
    ): void {
        $ids = self::sortedAccountIds($lines);
        $at = self::timestamp($now);

        // First posting on an account opens its balance row. Done in the same id order as the locks.
        foreach ($ids as $id) {
            $db->statement(
                'INSERT INTO ledger_balances (account_id, balance, last_entry_id, created_at, updated_at)
                 VALUES (?, 0, ?, ?, ?) ON CONFLICT (account_id) DO NOTHING',
                [$id, $entryId, $at, $at],
            );
        }

        $current = [];
        foreach ($db->select(
            'SELECT account_id, balance FROM ledger_balances WHERE account_id IN ('.implode(',', array_fill(0, count($ids), '?')).')
             ORDER BY account_id FOR UPDATE',
            $ids,
        ) as $row) {
            /** @var object{account_id: string, balance: int} $row */
            $current[$row->account_id] = (int) $row->balance;
        }

        $change = array_fill_keys($ids, 0);
        foreach ($lines as $line) {
            $type = AccountType::from($accounts[$line->accountId]->type);
            $change[$line->accountId] = self::add($change[$line->accountId], $type->balanceChange($line->debit, $line->credit));
        }

        foreach ($ids as $id) {
            $balance = self::add($current[$id], $change[$id]);
            $code = $accounts[$id]->code;
            if ($balance < 0 && ! in_array($code, self::MAY_GO_NEGATIVE, true)) {
                throw NegativeBalance::on($id, $code, $balance);
            }

            $db->update(
                'UPDATE ledger_balances SET balance = ?, last_entry_id = ?, updated_at = ? WHERE account_id = ?',
                [$balance, $entryId, $at, $id],
            );
        }
    }

    /**
     * @param  list<JournalLine>  $lines
     * @return list<string>
     */
    private static function sortedAccountIds(array $lines): array
    {
        $ids = array_values(array_unique(array_map(static fn (JournalLine $line): string => $line->accountId, $lines)));
        // Lower-case uuid text sorts the same way PostgreSQL sorts uuid values.
        sort($ids, SORT_STRING);

        return $ids;
    }

    /** Integer addition that refuses to overflow (PHP would silently turn the result into a float). */
    private static function add(int $a, int $b): int
    {
        if (($b > 0 && $a > PHP_INT_MAX - $b) || ($b < 0 && $a < PHP_INT_MIN - $b)) {
            throw UnbalancedEntry::tooLarge();
        }

        return $a + $b;
    }

    private static function timestamp(CarbonImmutable $at): string
    {
        return $at->utc()->format('Y-m-d H:i:s.uP');
    }
}
