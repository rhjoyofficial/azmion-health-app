<?php

declare(strict_types=1);

namespace App\Core\Database;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('core:partitions {--months= : months ahead of the current month (default: config core.partitions.months_ahead)}')]
#[Description('Create the missing monthly partitions of every partitioned table (idempotent)')]
final class PartitionsCommand extends Command
{
    public function handle(Partitions $partitions): int
    {
        $months = $this->option('months');
        $created = $partitions->ensureAll(is_numeric($months) ? (int) $months : null);

        if ($created === []) {
            $this->info('All partitions already exist.');
        }
        foreach ($created as $name) {
            $this->info("Created {$name}");
        }

        return self::SUCCESS;
    }
}
