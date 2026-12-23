<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Erasure;

use App\Core\Database\Casts\PgArray;
use App\Core\DataRights\ErasureContext;
use Illuminate\Support\Facades\DB;

/**
 * The `deletion_logs` rows of one erasure run (plan-WP-08 decision 33, "The deletion log, exactly"): one row for each
 * record deleted, anonymised or tombstoned, all with the values of the run. The rows of the login are TombstoneLogin's,
 * the rows of the files DeleteErasedFilesJob's.
 */
final class ErasureLog
{
    public const string TRIGGER = 'data_rights';

    public const string RULE = 'data_rights.deletion_request';

    /**
     * @param  list<string>  $ids
     * @param  'deleted'|'anonymised'|'tombstoned'  $method
     */
    public static function write(ErasureContext $ctx, string $table, array $ids, string $method): void
    {
        if ($ids === []) {
            return;
        }
        DB::insert(<<<'SQL'
            INSERT INTO deletion_logs (data_type, record_id, person_id, method, trigger, rule_key, rule_value, files_deleted, job_run_id, deleted_at)
            SELECT ?, id, ?, ?, ?, ?, ?, 0, ?, now() FROM unnest(?::uuid[]) AS gone (id)
            SQL, [$table, $ctx->personId, $method, $ctx->run->trigger, $ctx->run->ruleKey, $ctx->run->ruleValue, $ctx->run->jobRunId, PgArray::literal($ids)]);
    }

    /**
     * Deletes rows and logs each of them. The statement ends in RETURNING id.
     *
     * @param  literal-string  $sql
     * @param  list<mixed>  $bindings
     * @return int how many
     */
    public static function delete(ErasureContext $ctx, string $table, string $sql, array $bindings): int
    {
        return self::change($ctx, $table, $sql, $bindings, 'deleted');
    }

    /**
     * Empties columns of rows and logs each row. The statement ends in RETURNING id.
     *
     * @param  literal-string  $sql
     * @param  list<mixed>  $bindings
     * @return int how many
     */
    public static function anonymise(ErasureContext $ctx, string $table, string $sql, array $bindings): int
    {
        return self::change($ctx, $table, $sql, $bindings, 'anonymised');
    }

    /**
     * @param  literal-string  $sql
     * @param  list<mixed>  $bindings
     * @param  'deleted'|'anonymised'  $method
     */
    private static function change(ErasureContext $ctx, string $table, string $sql, array $bindings, string $method): int
    {
        $ids = array_values(array_map(fn (object $row): string => (string) data_get($row, 'id'), DB::select($sql, $bindings)));
        self::write($ctx, $table, $ids, $method);

        return count($ids);
    }
}
