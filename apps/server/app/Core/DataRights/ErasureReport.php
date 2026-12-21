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

    private function line(string $table, string $method, int $rows, ?string $detail): self
    {
        $this->lines[] = ['table' => $table, 'method' => $method, 'rows' => $rows, 'detail' => $detail];

        return $this;
    }
}
