<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Papers;

use App\Core\Time\Clock;
use App\Modules\Payments\Models\Invoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What a worker that died has left behind: baskets without a receipt, refunds without a credit note, papers without a file. Ids are uuidv7,
 * so the id itself says which rows are from the last weeks.
 */
final class MissingPapers
{
    private const int DAYS_BACK = 40;

    private const string NIL = '00000000-0000-0000-0000-000000000000';

    public function __construct(private readonly Clock $clock) {}

    /** @return list<string> checkout ids behind $after, the oldest first */
    public function baskets(int $limit = 200, ?string $after = null): array
    {
        return self::ids(<<<'SQL'
            SELECT c.id FROM checkouts c
            WHERE c.id > ? AND c.status IN ('paid', 'partially_refunded', 'refunded') AND c.money_paid_taka > 0
                AND NOT EXISTS (SELECT 1 FROM invoices i WHERE i.checkout_id = c.id AND i.kind = 'receipt')
            ORDER BY c.id LIMIT ?
            SQL, [$after ?? $this->since(), $limit]);
    }

    /**
     * By the entry of the decision, which has a uuidv7 of that moment: a second person may agree weeks after somebody asked. One decision
     * can stand behind several refunds, so the place on the way is the pair.
     *
     * @return list<string> refund ids behind $after, the oldest decision first; only the first try of the same money
     */
    public function refunds(int $limit = 200, ?string $after = null): array
    {
        return self::ids(<<<'SQL'
            SELECT r.id FROM refunds r
            WHERE (r.debt_entry_id, r.id) > (coalesce((SELECT a.debt_entry_id FROM refunds a WHERE a.id = ?), ?), ?)
                AND r.retry_of_id IS NULL AND r.debt_entry_id IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM invoices i WHERE i.refund_id = r.id AND i.kind = 'credit_note')
                AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.id = r.payment_id AND p.late_after_hold)
            ORDER BY r.debt_entry_id, r.id LIMIT ?
            SQL, [$after, $this->since(), $after ?? self::NIL, $limit]);
    }

    /**
     * Those that nobody has tried yet come first, then the one whose last try is the longest ago: papers that fail each time never stand
     * in front of the others. IssuePaper writes both times alike, RenderPaper::failed() moves the second one on.
     *
     * @return list<string> ids of papers without a file
     */
    public function files(int $limit = 200): array
    {
        return self::ids('SELECT id FROM invoices WHERE pdf_file_id IS NULL ORDER BY (updated_at > issued_at), updated_at, id LIMIT ?', [$limit]);
    }

    /** How many papers have waited for their file for more than a day. */
    public function late(): int
    {
        return $this->lateFiles()->count();
    }

    public function isLate(string $paperId): bool
    {
        return $this->lateFiles()->whereKey($paperId)->exists();
    }

    /** @return Builder<Invoice> */
    private function lateFiles(): Builder
    {
        return Invoice::query()->whereNull('pdf_file_id')->where('issued_at', '<', $this->clock->now()->subDay());
    }

    /**
     * @param  list<string|int|null>  $bindings
     * @return list<string>
     */
    private static function ids(string $sql, array $bindings): array
    {
        return array_map(strval(...), array_column(DB::select($sql, $bindings), 'id'));
    }

    /** The first uuidv7 of that moment. */
    private function since(): string
    {
        $hex = str_pad(dechex((int) $this->clock->now()->subDays(self::DAYS_BACK)->getTimestampMs()), 12, '0', STR_PAD_LEFT);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).substr(self::NIL, 13);
    }
}
