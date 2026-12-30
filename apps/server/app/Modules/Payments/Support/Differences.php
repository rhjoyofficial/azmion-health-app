<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Time\Clock;
use App\Modules\Payments\Enums\DifferenceKind;
use App\Modules\Payments\Models\MoneyDifference;
use Illuminate\Support\Facades\DB;

/**
 * The one list of what does not agree (plan-WP-13 decision 41). One open row for one kind and one thing, held by the database; seen again
 * it keeps its first day. It is `gone` when both sides are equal, and nobody has to click for that.
 */
final class Differences
{
    public function __construct(private readonly Clock $clock) {}

    /**
     * @param  array<string, string>  $about  payment_id, refund_id, settlement_row_id or ledger_account_id => its id
     * @param  bool  $evenIfSolved  open it again although a person closed the very same one; for sums that are wrong as long as they are wrong
     */
    public function see(DifferenceKind $kind, array $about, int $expectedPaisa, int $foundPaisa, bool $evenIfSolved = false): void
    {
        if (! $evenIfSolved && MoneyDifference::query()->where('kind', $kind->value)->where($about)->where('status', 'solved')
            ->where('expected_paisa', $expectedPaisa)->where('found_paisa', $foundPaisa)->exists()) {
            return;
        }
        $now = $this->now();
        $columns = implode(', ', array_keys($about));
        $marks = implode(', ', array_fill(0, count($about), '?'));
        DB::insert(<<<SQL
            INSERT INTO money_differences (kind, {$columns}, expected_paisa, found_paisa, found_at, last_seen_at, created_at, updated_at)
            VALUES (?, {$marks}, ?, ?, ?, ?, ?, ?)
            ON CONFLICT (kind, payment_id, refund_id, settlement_row_id, ledger_account_id, invoice_id, wallet_payout_id) WHERE status = 'open'
            DO UPDATE SET expected_paisa = excluded.expected_paisa, found_paisa = excluded.found_paisa,
                last_seen_at = greatest(money_differences.last_seen_at, excluded.last_seen_at), updated_at = excluded.updated_at
            SQL, [$kind->value, ...array_values($about), $expectedPaisa, $foundPaisa, $now, $now, $now, $now]);
    }

    /**
     * Both sides are equal.
     *
     * @param  list<DifferenceKind>  $kinds
     * @param  array<string, string>  $about
     */
    public function gone(array $kinds, array $about): void
    {
        MoneyDifference::query()->whereIn('kind', array_column($kinds, 'value'))->where($about)->where('status', 'open')->update(['status' => 'gone', 'solved_at' => $this->now()]);
    }

    /**
     * Both sides are equal for all of these.
     *
     * @param  list<string>  $ids
     */
    public function goneFor(DifferenceKind $kind, string $column, array $ids): void
    {
        MoneyDifference::query()->where('kind', $kind->value)->where('status', 'open')->whereIn($column, $ids)->update(['status' => 'gone', 'solved_at' => $this->now()]);
    }

    /**
     * Both sides are equal for everything that is not named here.
     *
     * @param  list<string>  $ids  what still differs
     */
    public function goneBut(DifferenceKind $kind, string $column, array $ids): void
    {
        MoneyDifference::query()->where('kind', $kind->value)->where('status', 'open')->whereNotIn($column, $ids)->update(['status' => 'gone', 'solved_at' => $this->now()]);
    }

    private function now(): string
    {
        return $this->clock->now()->utc()->format('Y-m-d H:i:s.uP');
    }
}
