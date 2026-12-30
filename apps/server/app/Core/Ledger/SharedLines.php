<?php

declare(strict_types=1);

namespace App\Core\Ledger;

use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Ledger\Models\JournalLine;
use App\Core\Time\DhakaTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/** The lines of one account that belongs to nobody in particular, a page at a time, the newest first. A plain read. */
final readonly class SharedLines
{
    public function __construct(private LedgerAccounts $accounts) {}

    /**
     * @param  Request  $request  `filter[from]` and `filter[to]` are days of Dhaka, both included; `filter[account]` was read by the caller
     * @return array{data: list<array{id: string, at: string, kind: string|null, debitTaka: int, creditTaka: int, number: int|null}>, meta: array<string, mixed>}
     *
     * @throws InvalidListQuery
     */
    public function page(string $code, Request $request): array
    {
        $day = static fn (string $name, string $value): string => preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1 && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))
            ? $value : throw InvalidListQuery::filter($name, 'Not a day.');
        $page = ListQuery::from($request)->filters([
            'account' => static fn (Builder $query): Builder => $query,
            'from' => static fn (Builder $query, string $from): Builder => $query->where('journal_lines.occurred_at', '>=', DhakaTime::dayStart($day('from', $from))->utc()),
            'to' => static fn (Builder $query, string $to): Builder => $query->where('journal_lines.occurred_at', '<', DhakaTime::dayStart($day('to', $to))->addDay()->utc()),
        ])->defaultSort('-occurred_at')->cursor(JournalLine::query()->where('account_id', $this->accounts->shared($code))->with('entry'));

        return ['data' => array_map(static fn (JournalLine $line): array => [
            'id' => $line->id, 'at' => $line->occurred_at->toIso8601ZuluString(), 'kind' => $line->entry?->kind->value,
            'debitTaka' => $line->debit_amount, 'creditTaka' => $line->credit_amount, 'number' => $line->entry?->seq,
        ], $page->data), 'meta' => $page->meta];
    }
}
