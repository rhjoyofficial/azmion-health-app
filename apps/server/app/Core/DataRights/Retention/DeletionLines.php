<?php

declare(strict_types=1);

namespace App\Core\DataRights\Retention;

use App\Core\DataRights\ErasureRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** The lines of `deletion_logs` for rows a rule took: ids and the rule, never a word of what stood there. */
final class DeletionLines
{
    /**
     * @param  array<string, string|null>  $people  id of the row => id of its person
     * @param  'deleted'|'anonymised'  $method
     */
    public static function write(ErasureRun $run, string $table, array $people, CarbonImmutable $at, string $method = 'deleted'): void
    {
        $lines = [];
        foreach ($people as $id => $personId) {
            $lines[] = [
                'data_type' => $table, 'record_id' => $id, 'person_id' => $personId, 'method' => $method, 'trigger' => $run->trigger, 'rule_key' => $run->ruleKey,
                'rule_value' => $run->ruleValue, 'files_deleted' => 0, 'job_run_id' => $run->jobRunId, 'deleted_at' => $at->format('Y-m-d H:i:s.uP'),
            ];
        }
        if ($lines !== []) {
            DB::table('deletion_logs')->insert($lines);
        }
    }
}
