<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Database\Casts\PgArray;
use App\Core\DataRights\ErasureRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The `deletion_logs` rows of one erasure in this module: one for each record, with the values of the run and no person,
 * because a doctor has none (plan-WP-11 decision 58). The rows of the login are written by TombstoneLogin.
 */
final readonly class DoctorErasureLog
{
    public function __construct(private ErasureRun $values, private CarbonImmutable $at) {}

    /**
     * @param  list<string>  $ids
     * @param  'deleted'|'anonymised'|'tombstoned'  $method
     */
    public function write(string $table, array $ids, string $method, int $files = 0): void
    {
        if ($ids === []) {
            return;
        }
        DB::insert(<<<'SQL'
            INSERT INTO deletion_logs (data_type, record_id, person_id, method, trigger, rule_key, rule_value, files_deleted, job_run_id, deleted_at)
            SELECT ?, id, NULL, ?, ?, ?, ?, ?, ?, ? FROM unnest(?::uuid[]) AS gone (id)
            SQL, [$table, $method, $this->values->trigger, $this->values->ruleKey, $this->values->ruleValue, $files, $this->values->jobRunId,
            $this->at->format('Y-m-d H:i:s.uP'), PgArray::literal($ids)]);
    }

    /**
     * Runs a statement that ends in RETURNING id, and logs each row it answers: a DELETE, or an UPDATE with 'anonymised'.
     *
     * @param  literal-string  $sql
     * @param  list<mixed>  $bindings
     * @param  'deleted'|'anonymised'  $method
     */
    public function run(string $table, string $sql, array $bindings, string $method = 'deleted'): void
    {
        $this->write($table, array_values(array_map(fn (object $row): string => (string) data_get($row, 'id'), DB::select($sql, $bindings))), $method);
    }
}
