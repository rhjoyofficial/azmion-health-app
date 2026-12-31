<?php

declare(strict_types=1);

namespace App\Core\DataRights\HealthRecord;

use App\Core\Database\Casts\PgArray;
use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\Retention\DeletionLines;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** The end of one record: every row that goes gets its line in the deletion log, and the files are noted until their content is gone. */
final class HealthRecordEnding
{
    public const string ERASED = '(erased text)';

    private int $files = 0;

    public function __construct(public readonly string $personId, public readonly CarbonImmutable $at, private readonly ErasureRun $run) {}

    /** How many files were noted. */
    public function files(): int
    {
        return $this->files;
    }

    /**
     * @param  literal-string  $table
     * @param  literal-string  $where  with one `?` for the person, unless other values are given
     * @param  list<mixed>|null  $bindings
     * @param  list<literal-string>  $files  columns with the id of a file that goes with the row
     */
    public function delete(string $table, string $where, ?array $bindings = null, array $files = []): void
    {
        $columns = implode(', ', ['id', ...$files]);
        $gone = DB::select("DELETE FROM {$table} WHERE {$where} RETURNING {$columns}", $bindings ?? [$this->personId]);
        $this->write($table, $gone, 'deleted');
        $this->filesGo(array_merge(...array_map(static fn (string $column): array => array_column($gone, $column), $files)));
    }

    /**
     * The row stays, for the money or for an order, and says nothing about health any more.
     *
     * @param  literal-string  $table
     * @param  literal-string  $set
     * @param  literal-string  $where
     * @param  list<mixed>  $bindings
     */
    public function empty(string $table, string $set, string $where, array $bindings): void
    {
        $this->write($table, DB::select("UPDATE {$table} SET {$set} WHERE {$where} RETURNING id", $bindings), 'anonymised');
    }

    /** @param  array<mixed>  $fileIds  what is no uuid is left out: not every row has a file */
    public function filesGo(array $fileIds): void
    {
        $fileIds = array_values(array_unique(array_filter($fileIds, is_string(...))));
        if ($fileIds !== []) {
            $this->files += DB::update('UPDATE files SET ended_person_id = ?, original_name_enc = NULL WHERE id = ANY (?::uuid[]) AND deleted_at IS NULL AND ended_person_id IS NULL',
                [$this->personId, PgArray::literal($fileIds)]);
        }
    }

    /**
     * @param  array<mixed>  $rows
     * @param  'deleted'|'anonymised'  $method
     */
    private function write(string $table, array $rows, string $method): void
    {
        foreach (array_chunk($rows, 500) as $some) {
            DeletionLines::write($this->run, $table, array_fill_keys(array_map(static fn (mixed $row): string => (string) data_get($row, 'id'), $some), $this->personId), $this->at, $method);
        }
    }
}
