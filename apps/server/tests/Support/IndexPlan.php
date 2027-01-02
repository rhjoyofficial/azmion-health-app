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
        foreach (array_unique(array_merge(...array_map(self::tablesOf(...), array_unique($tables[1])))) as $table) {
            DB::statement('ANALYZE '.$table);
        }
        DB::statement('SET LOCAL enable_seqscan = off');
        // A plan that needs a Sort loses to one that reads an index in order: PostgreSQL 18 counts disabled nodes before
        // cost. Without this, a table whose pages outlive its rows (after a race test) made an index that only filters,
        // plus a Sort, a hair cheaper than the index built for the query's ORDER BY (slots, 17 Dec 2026).
        DB::statement('SET LOCAL enable_sort = off');

        return collect(DB::select('EXPLAIN '.$sql, $bindings))->map(fn (object $row): string => $row->{'QUERY PLAN'})->implode("\n");
    }

    /**
     * First thing in a test that fills a table and asks for a partial index: dead entries of rolled back tests stay in an index until a
     * vacuum, and 93 pages for 20 rows made the right index dearer than the primary key. PostgreSQL refuses it once the test has written.
     */
    public static function clean(string $table): void
    {
        DB::statement('REINDEX TABLE '.$table);
    }

    /**
     * How each index of a table stood when a plan surprised us: its pages, its rows in the statistics, and the two marks that make
     * PostgreSQL leave an index out. For the message of a test that is red now and then.
     */
    public static function indexesOf(string $table): string
    {
        return implode("\n", array_column(DB::select(<<<'SQL'
            SELECT format('%s: %s pages, %s rows, valid %s, waits for old snapshots %s', c.relname, pg_relation_size(c.oid) / 8192, c.reltuples, i.indisvalid, i.indcheckxmin) AS line
              FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE i.indrelid = to_regclass(?) ORDER BY c.relname
            SQL, [$table]), 'line'));
    }

    /**
     * The tables a name stands for: itself, or what a view reads, also through another view. ANALYZE passes over a view with a
     * warning only, so the tables behind it kept the statistics of whatever ran before. None for a name of the query itself.
     *
     * @return list<string>
     */
    private static function tablesOf(string $name): array
    {
        return array_column(DB::select(<<<'SQL'
            WITH RECURSIVE reads AS (
                SELECT to_regclass(?)::oid AS id
                UNION
                SELECT d.refobjid FROM reads
                  JOIN pg_rewrite r ON r.ev_class = reads.id
                  JOIN pg_depend d ON d.classid = 'pg_rewrite'::regclass AND d.objid = r.oid AND d.refclassid = 'pg_class'::regclass
            )
            SELECT c.oid::regclass::text AS name FROM reads JOIN pg_class c ON c.oid = reads.id WHERE c.relkind IN ('r', 'p') ORDER BY 1
            SQL, [$name]), 'name');
    }
}
