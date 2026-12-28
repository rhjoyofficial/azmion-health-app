<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Papers;

use App\Core\Time\Clock;
use Illuminate\Support\Facades\DB;

/**
 * What a worker that died has left behind: baskets without a receipt, refunds without a credit note, papers without a file. The ids are
 * uuidv7, so the key itself says which rows are from the last weeks.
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

    /** @return list<string> refund ids behind $after, the oldest first; only the first try of the same money */
    public function refunds(int $limit = 200, ?string $after = null): array
    {
        return self::ids(<<<'SQL'
            SELECT r.id FROM refunds r
            WHERE r.id > ? AND r.retry_of_id IS NULL AND r.debt_entry_id IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM invoices i WHERE i.refund_id = r.id AND i.kind = 'credit_note')
                AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.id = r.payment_id AND p.late_after_hold)
            ORDER BY r.id LIMIT ?
            SQL, [$after ?? $this->since(), $limit]);
    }

    /** @return list<string> ids of papers without a file, the oldest first */
    public function files(int $limit = 200): array
    {
        return self::ids('SELECT id FROM invoices WHERE pdf_file_id IS NULL ORDER BY issued_at, id LIMIT ?', [$limit]);
    }

    /**
     * @param  list<string|int>  $bindings
     * @return list<string>
     */
    private static function ids(string $sql, array $bindings): array
    {
        return array_values(array_map(static fn (object $row): string => (string) $row->id, DB::select($sql, $bindings)));
    }

    /** The first uuidv7 of that moment. */
    private function since(): string
    {
        $hex = str_pad(dechex((int) $this->clock->now()->subDays(self::DAYS_BACK)->getTimestampMs()), 12, '0', STR_PAD_LEFT);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).substr(self::NIL, 13);
    }
}
