<?php

declare(strict_types=1);

namespace App\Core\Sample;

/** What one sample run wrote or removed: rows per table, and the file that lists the test logins (FR-FND-15). */
final class SampleTally
{
    /** @var array<string, int> */
    private array $rows = [];

    private ?string $loginsFile = null;

    public function add(string $table, int $rows): void
    {
        $this->rows[$table] = ($this->rows[$table] ?? 0) + $rows;
    }

    /** Path of the seed file listing one test login per role. The path only: never its contents. */
    public function setLoginsFile(string $path): void
    {
        $this->loginsFile = $path;
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        ksort($this->rows);

        return $this->rows;
    }

    public function loginsFile(): ?string
    {
        return $this->loginsFile;
    }
}
