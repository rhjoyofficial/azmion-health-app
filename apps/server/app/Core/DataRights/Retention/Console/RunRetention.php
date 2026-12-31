<?php

declare(strict_types=1);

namespace App\Core\DataRights\Retention\Console;

use App\Core\DataRights\Retention\Models\RetentionRun;
use App\Core\DataRights\Retention\RetentionNight;
use App\Core\DataRights\Retention\RetentionRules;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Every night (plan-WP-25 decision 7). `--count` takes nothing and says what would go. */
#[Signature('retention:run {--count : only count, delete nothing} {--rule= : one rule instead of all}')]
#[Description('Delete what is past its days or years, rule by rule')]
final class RunRetention extends Command
{
    public function handle(RetentionNight $night, RetentionRules $rules): int
    {
        $only = $this->option('rule');
        if ($only !== null && ! array_key_exists((string) $only, $rules->all())) {
            $this->error('There is no such rule. The rules: '.implode(', ', array_keys($rules->all())));

            return self::FAILURE;
        }
        $runs = $night->run($only === null ? null : (string) $only, (bool) $this->option('count'));
        foreach ($runs as $run) {
            $this->line("{$run->rule}: {$run->status}, {$run->due} due, {$run->held} held, {$run->deleted} deleted".($run->reason === null ? '' : " ({$run->reason})"));
        }

        return array_filter($runs, fn (RetentionRun $run): bool => $run->status === 'failed') === [] ? self::SUCCESS : self::FAILURE;
    }
}
