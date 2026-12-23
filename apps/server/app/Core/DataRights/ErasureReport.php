<?php

declare(strict_types=1);

namespace App\Core\DataRights;

/**
 * What one section's erase() did (plan-WP-08 decision 33): per table, rows deleted, anonymised (which columns) or kept
 * (why). EraseAccount writes it into the request's encrypted outcome.
 */
final class ErasureReport
{
    /** @var list<array{table: string, method: string, rows: int, detail: ?string}> */
    private array $lines = [];

    /** @var array<string, string> file id => file id */
    private array $files = [];

    public function deleted(string $table, int $rows): self
    {
        return $this->line($table, 'deleted', $rows, null);
    }

    /** @param list<string> $columns */
    public function anonymised(string $table, int $rows, array $columns): self
    {
        return $this->line($table, 'anonymised', $rows, implode(',', $columns));
    }

    public function kept(string $table, int $rows, string $reason): self
    {
        return $this->line($table, 'kept', $rows, $reason);
    }

    /** @return list<array{table: string, method: string, rows: int, detail: ?string}> */
    public function lines(): array
    {
        return $this->lines;
    }

    /**
     * The files this section hands over: they are deleted after the commit, one `deletion_logs` row each, and never inside
     * the transaction, because a file that is gone cannot come back with a rollback (plan-WP-08 decision 31). They are not
     * in lines(): an id is for the job, never for the outcome a person reads.
     *
     * @param  list<string>  $fileIds
     */
    public function files(array $fileIds): self
    {
        $this->files += array_combine($fileIds, $fileIds);

        return $this;
    }

    /** @return list<string> the ids handed over, each once */
    public function fileIds(): array
    {
        return array_values($this->files);
    }

    private function line(string $table, string $method, int $rows, ?string $detail): self
    {
        $this->lines[] = ['table' => $table, 'method' => $method, 'rows' => $rows, 'detail' => $detail];

        return $this;
    }
}
