<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Backups;

use App\Core\Audit\AuditSealer;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Factory as Disks;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Looks at a restored copy and says whether the app could live on it (plan-WP-25 decision 6): every table has the rows that were counted at
 * that place of the log, the audit trail and the ledger are whole, and sealed words and files open with our keys. It only reads. The proof
 * names tables, columns and numbers, never what stands in them.
 */
final readonly class RestoreCheck
{
    /** So many sealed columns and so many files are opened, picked anew each time. */
    private const int PICKS = 20;

    public function __construct(private FileStore $files, private Disks $disks) {}

    /**
     * @param  array<string, int>  $tables  what was counted at the source
     * @param  CarbonImmutable  $takenAt  when
     * @param  CarbonImmutable|null  $filesUntil  every file older than this must lie among the copies
     * @return array{problems: array<string, mixed>, tables: int, rows: int, audit_days: int, columns: int, files: int, opened: int}
     */
    public function run(array $tables, CarbonImmutable $takenAt, ?CarbonImmutable $filesUntil): array
    {
        $found = TableCounts::now(DB::connection());
        $seals = new AuditSealer(self::at($takenAt))->verify();
        $columns = $this->columns();
        $files = $filesUntil === null ? ['seen' => 0, 'opened' => 0, 'missing' => 0, 'spoiled' => 0] : $this->files($filesUntil);

        $problems = array_filter([
            'rows' => $this->differences($tables, $found),
            'audit' => count($seals['problems']),
            'ledger' => (int) DB::scalar('SELECT count(*) FROM (SELECT entry_id FROM journal_lines GROUP BY entry_id HAVING sum(debit_amount) <> sum(credit_amount)) wrong'),
            'columns' => $columns['closed'],
            // Without a single one the drill has not shown that our keys fit.
            'nothing_opened' => $columns['opened'] === 0 && ($tables['users'] ?? 0) > 0,
            'files_missing' => $files['missing'],
            'files_spoiled' => $files['spoiled'],
        ]);

        return ['problems' => $problems, 'tables' => count($found), 'rows' => array_sum($found), 'audit_days' => $seals['days'],
            'columns' => $columns['opened'], 'files' => $files['seen'], 'opened' => $files['opened']];
    }

    /**
     * @param  array<string, int>  $was
     * @param  array<string, int>  $is
     * @return array<string, array{int|null, int|null}> table => was and is; null: there is no such table
     */
    private function differences(array $was, array $is): array
    {
        $wrong = [];
        foreach (array_unique([...array_keys($was), ...array_keys($is)]) as $table) {
            if (($was[$table] ?? null) !== ($is[$table] ?? null)) {
                $wrong[$table] = [$was[$table] ?? null, $is[$table] ?? null];
            }
        }

        return $wrong;
    }

    /** @return array{opened: int, closed: list<string>} */
    private function columns(): array
    {
        $columns = DB::select("SELECT c.table_name, c.column_name FROM information_schema.columns c
            JOIN pg_class t ON t.relname = c.table_name AND t.relnamespace = 'public'::regnamespace AND NOT t.relispartition AND t.relkind IN ('r', 'p')
            WHERE c.table_schema = 'public' AND c.column_name LIKE '%\\_enc' AND c.data_type = 'text' ORDER BY random()");
        [$opened, $closed] = [0, []];
        foreach ($columns as $column) {
            [$table, $name] = [(string) data_get($column, 'table_name'), (string) data_get($column, 'column_name')];
            $value = DB::table($table)->whereNotNull($name)->inRandomOrder()->value($name);
            if (! is_string($value) || $value === '') {
                continue;
            }
            try {
                Crypt::decryptString($value);
                $opened++;
            } catch (Throwable) {
                $closed[] = "{$table}.{$name}";
            }
            if ($opened + count($closed) >= self::PICKS) {
                break;
            }
        }

        return ['opened' => $opened, 'closed' => $closed];
    }

    /** @return array{seen: int, opened: int, missing: int, spoiled: int} */
    private function files(CarbonImmutable $until): array
    {
        $done = ['seen' => 0, 'opened' => 0, 'missing' => 0, 'spoiled' => 0];
        $copies = $this->disks->disk((string) config('core.backup.outside_disk'));
        $all = StoredFile::query()->whereIn('bucket', FilesCopy::BUCKETS)->whereNull('deleted_at')->where('created_at', '<', $until);
        foreach ((clone $all)->select(['id', 'bucket', 'object_key'])->lazyById(1000) as $file) {
            $done['seen']++;
            $done['missing'] += $copies->exists(FilesCopy::path($file)) ? 0 : 1;
        }
        foreach ($all->inRandomOrder()->limit(self::PICKS)->get() as $file) {
            if ($copies->exists(FilesCopy::path($file))) {
                $done[$this->opens($file) ? 'opened' : 'spoiled']++;
            }
        }

        return $done;
    }

    /** Piece by piece: a recording is larger than the memory. */
    private function opens(StoredFile $file): bool
    {
        try {
            $hash = hash_init('sha256');
            foreach ($this->files->chunks($file) as $piece) {
                hash_update($hash, $piece);
            }

            return hash_equals((string) $file->sha256, hash_final($hash));
        } catch (Throwable) {
            return false;
        }
    }

    /** The trail is judged as of the copy: the day of today has no seal in it. */
    private static function at(CarbonImmutable $moment): Clock
    {
        return new readonly class($moment) implements Clock
        {
            public function __construct(private CarbonImmutable $moment) {}

            public function now(): CarbonImmutable
            {
                return $this->moment;
            }
        };
    }
}
