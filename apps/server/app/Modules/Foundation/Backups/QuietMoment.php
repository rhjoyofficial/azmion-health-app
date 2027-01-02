<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Backups;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use LogicException;

/**
 * Counts every table as it stood at one place of the log, without holding anybody up (plan-WP-25 decision 6).
 *
 * The place is read first, then nobody else of this database may be in the middle of writing, then the view of the counts is taken. When
 * the log has not moved until then, whatever was written before the place is in the view and nothing that came after. A few milliseconds
 * of silence are enough; the counting itself runs in that view while the others write on.
 *
 * The account of the app may not see what the others do. The database counts them for it (writers_now, migration 2026_12_31_025052).
 */
final readonly class QuietMoment implements MomentOfTheSource
{
    private const int TRIES = 3000;

    private const int PAUSE_MS = 20;

    public function take(): array
    {
        $db = DB::connection();
        if ($db->transactionLevel() > 0) {
            throw new LogicException('the moment of the source is taken outside of any transaction');
        }
        for ($try = 0; $try < self::TRIES; $try++) {
            $lsn = (string) $db->scalar('SELECT pg_current_wal_insert_lsn()');
            if ((int) $db->scalar('SELECT writers_now()') === 0) {
                $tables = $this->countAt($db, $lsn);
                if ($tables !== null) {
                    return ['lsn' => $lsn, 'tables' => $tables];
                }
            }
            Sleep::for(self::PAUSE_MS)->milliseconds();
        }

        throw new NoQuietMoment('nobody stopped writing for a moment');
    }

    /** @return array<string, int>|null null: the log moved before the view was taken */
    private function countAt(Connection $db, string $lsn): ?array
    {
        $db->unprepared('BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');
        try {
            return (string) $db->scalar('SELECT pg_current_wal_insert_lsn()') === $lsn ? TableCounts::now($db) : null;
        } finally {
            $db->unprepared('ROLLBACK');
        }
    }
}
