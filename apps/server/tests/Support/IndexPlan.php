<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * The plan PostgreSQL makes for a query, for the tests that say which index serves it (IndexUseTest and the index
 * tests of a module). The tables are near empty in a test, so the planner would rightly pick a sequential scan;
 * `enable_seqscan = off` (SET LOCAL: this test's transaction only) makes it show which index it CAN use.
 */
final class IndexPlan
{
    /**
     * @param  list<mixed>  $bindings
     * @return string The plan as text, one node per line.
     */
    public static function of(string $sql, array $bindings = []): string
    {
        // Fresh statistics for every table the query reads (inside this test's transaction, rolled back after): rows other
        // tests committed and deleted (the race tests) leave statistics that let PostgreSQL 18 pick a skip scan on an
        // unrelated index whose cost on a near-empty table is close (13 Dec, bookings_id_doctor_unique; flaky 1 run in 5).
        // Eloquent writes the names in quotes; a name the query gives itself (WITH) is no table.
        preg_match_all('/\b(?:FROM|JOIN)\s+"?([a-z_][a-z0-9_]*)"?/i', $sql, $tables);
        foreach (array_unique($tables[1]) as $table) {
            if (DB::scalar('SELECT to_regclass(?) IS NOT NULL', [$table]) === true) {
                DB::statement('ANALYZE '.$table);
            }
        }
        DB::statement('SET LOCAL enable_seqscan = off');
        // A plan that needs a Sort loses to one that reads an index in order: PostgreSQL 18 counts disabled nodes before
        // cost. Without this, a table whose pages outlive its rows (after a race test) made an index that only filters,
        // plus a Sort, a hair cheaper than the index built for the query's ORDER BY (slots, 17 Dec 2026).
        DB::statement('SET LOCAL enable_sort = off');

        return collect(DB::select('EXPLAIN '.$sql, $bindings))->map(fn (object $row): string => $row->{'QUERY PLAN'})->implode("\n");
    }
}
