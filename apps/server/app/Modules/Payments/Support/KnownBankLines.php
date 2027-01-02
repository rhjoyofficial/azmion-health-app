<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Database\Casts\PgArray;
use Illuminate\Support\Facades\DB;

/**
 * The lines of a file that an earlier file brought already. The same report saved in another way is another file and the same money, so the lines
 * are compared: number, sum, fee and day. A line without a day is the same as one with any day, because a report can be sent without that column.
 * The gateway is not asked: our numbers are ours alone. Asked under the lock of the file (ImportBankFile).
 */
final class KnownBankLines
{
    private const int AT_ONCE = 500;

    /**
     * @param  list<BankRow>  $rows
     * @return array<int, string> line of this file => the import that had it
     */
    public function of(array $rows): array
    {
        $known = [];
        foreach (array_chunk($rows, self::AT_ONCE) as $some) {
            $numbers = array_values(array_unique(array_map(static fn (BankRow $row): string => $row->number, $some)));
            $before = [];
            foreach (DB::select('SELECT tran_id, amount_paisa, fee_paisa, settled_on::text AS day, import_id FROM settlement_rows WHERE tran_id = ANY (?::text[])', [PgArray::literal($numbers)]) as $one) {
                $before[self::key((string) $one->tran_id, (int) $one->amount_paisa, (int) $one->fee_paisa)][] = [$one->day, (string) $one->import_id];
            }
            foreach ($some as $row) {
                foreach ($before[self::key($row->number, $row->amountPaisa, $row->feePaisa)] ?? [] as [$day, $importId]) {
                    if ($day === null || $row->day === null || $day === $row->day) {
                        $known[$row->line] = $importId;
                    }
                }
            }
        }

        return $known;
    }

    private static function key(string $number, int $amountPaisa, int $feePaisa): string
    {
        return "{$number}|{$amountPaisa}|{$feePaisa}";
    }
}
