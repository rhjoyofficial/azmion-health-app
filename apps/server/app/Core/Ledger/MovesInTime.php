<?php

declare(strict_types=1);

namespace App\Core\Ledger;

use App\Core\Time\DhakaTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What the entries of a time put on each account, added up by the database: for the numbers of a day and for reports. A plain read, one
 * query however long the time is. A correction counts as the entry it takes back, with the other sign: a payment that was booked by mistake
 * is a payment less, not a new kind of money.
 *
 * @phpstan-type Move array{day: string|null, kind: EntryKind, code: string, owner: string|null, label: string|null, debit: int, credit: int}
 */
final class MovesInTime
{
    /**
     * @param  CarbonImmutable  $until  the first moment that no longer counts
     * @param  bool  $byDay  apart for each day of Dhaka
     * @param  bool  $byOwner  apart for each owner of an account
     * @param  string|null  $label  SQL of the calling module that says what an entry belongs to, from `s.source_type`, `s.source_id` and
     *                              `s.id`. Fixed text, never anything typed
     * @return list<Move> by day, label, owner; `debit` and `credit` can be below 0 by a correction
     */
    public function sums(Book $book, CarbonImmutable $from, CarbonImmutable $until, bool $byDay = false, bool $byOwner = false, ?string $label = null): array
    {
        $day = $byDay ? "to_char(e.occurred_at AT TIME ZONE '".DhakaTime::ZONE."', 'YYYY-MM-DD')" : 'NULL::text';
        $owner = $byOwner ? 'a.owner_id::text' : 'NULL::text';
        $label = $label === null ? 'NULL::text' : "({$label})::text";
        // The label is asked once for each entry, not once for each of its lines.
        $rows = DB::select(<<<SQL
            WITH moved AS MATERIALIZED (
                SELECT e.id, {$day} AS day, s.kind, e.reverses_entry_id IS NOT NULL AS taken_back, {$label} AS label
                FROM journal_entries e JOIN journal_entries s ON s.id = coalesce(e.reverses_entry_id, e.id)
                WHERE e.book = ? AND e.occurred_at >= ? AND e.occurred_at < ?
            )
            SELECT m.day, m.kind, a.code, {$owner} AS owner, m.label,
                sum(CASE WHEN m.taken_back THEN -l.credit_amount ELSE l.debit_amount END)::bigint AS debit,
                sum(CASE WHEN m.taken_back THEN -l.debit_amount ELSE l.credit_amount END)::bigint AS credit
            FROM moved m JOIN journal_lines l ON l.entry_id = m.id JOIN ledger_accounts a ON a.id = l.account_id
            GROUP BY 1, 2, 3, 4, 5
            ORDER BY 1, 5 NULLS LAST, 4 NULLS LAST, 2, 3
            SQL, [$book->value, $from->format('Y-m-d H:i:s.uP'), $until->format('Y-m-d H:i:s.uP')]);

        $moves = [];
        foreach ($rows as $row) {
            /** @var object{day: string|null, kind: string, code: string, owner: string|null, label: string|null, debit: int|string, credit: int|string} $row */
            $moves[] = ['day' => $row->day, 'kind' => EntryKind::from($row->kind), 'code' => $row->code, 'owner' => $row->owner, 'label' => $row->label,
                'debit' => (int) $row->debit, 'credit' => (int) $row->credit];
        }

        return $moves;
    }
}
