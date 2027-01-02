<?php

declare(strict_types=1);

namespace App\Core\Health\Checks;

use App\Core\Database\Partitions;
use App\Core\Health\HealthCheck;
use RuntimeException;

/**
 * Red when a large table has too few months ahead. A row without its month is refused, also one of the audit log, and then no change can be
 * saved at all. On a server only the owner account can make a month (infra/server/runbooks/release.md, step 7), so somebody has to know early.
 */
final readonly class TablePartsCheck implements HealthCheck
{
    public function __construct(private Partitions $partitions) {}

    public function name(): string
    {
        return 'table_parts';
    }

    public function run(): void
    {
        $missing = $this->partitions->firstMissing(config()->integer('core.partitions.alarm_below'));
        if ($missing !== []) {
            throw new RuntimeException('table_parts: not there: '.implode(', ', $missing));
        }
    }
}
