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
        $months = is_numeric($months) ? (int) $months : config()->integer('core.partitions.months_ahead');
        $created = $partitions->ensureAll($months);
        $missing = $partitions->firstMissing($months);

        foreach ($created as $name) {
            $this->info("Created {$name}");
        }
        if ($missing !== []) {
            // No failure: nobody can act on one each month, and the health page is red long before a month is needed (TablePartsCheck).
            $this->warn('Not there: '.implode(', ', $missing));
            $this->warn('This account may not make them. On the server: dc run --rm owner php artisan core:partitions --months=24');
        } elseif ($created === []) {
            $this->info('All partitions already exist.');
        }

        return self::SUCCESS;
    }
}
