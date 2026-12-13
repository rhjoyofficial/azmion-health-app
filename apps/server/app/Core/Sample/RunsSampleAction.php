<?php

declare(strict_types=1);

namespace App\Core\Sample;

use Illuminate\Console\Command;

/**
 * The shared body of sample:seed and sample:reset: run, then print the outcome. Any refusal or failure exits 1.
 *
 * @phpstan-require-extends Command
 */
trait RunsSampleAction
{
    protected function runAction(SampleRunner $runner, SampleAction $action): int
    {
        try {
            $run = $runner->run($action);
        } catch (SampleModeRefusal|SampleRunFailed $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $counts = $run->counts ?? [];
        $this->info("Sample {$action->value} finished (run {$run->id}, seed version {$run->seed_version}).");
        if ($counts === []) {
            $this->line('No sample data is registered yet: nothing was written.');
        } else {
            $this->table(['Table', 'Rows'], array_map(null, array_keys($counts), array_values($counts)));
        }
        if ($run->logins_file !== null) {
            $this->line("Test logins: {$run->logins_file}");
        }

        return self::SUCCESS;
    }
}
