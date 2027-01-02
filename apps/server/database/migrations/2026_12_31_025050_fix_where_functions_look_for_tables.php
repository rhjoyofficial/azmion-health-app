<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Hardening of the database, 1 of 4 (package 25h). A function looked for its tables where the session told it to, and a temporary table stands
 * in front of a real one of the same name. So an empty `roles` of one's own was enough to take a right from the admin role: the guard looked
 * there for the admin. Every function of ours that reads a table now has its own fixed place to look: the tables of the database first, those
 * of the session last.
 *
 * Left out: functions of extensions, and the small SQL functions that only reckon with what they are given (IMMUTABLE). Those read no table, a
 * name of a function is never looked for among the temporary ones, and one of them stands in three indexes.
 *
 * current_schema() is the first place, so pg_catalog from now on. One function asked it for our tables (payments_assert_can_go_back, which stops a
 * rollback over money it would lose) and would have found none: it says 'public' now.
 *
 * A function that is made later writes the same line behind its LANGUAGE (SmallAccountSchemaTest counts them all). CREATE OR REPLACE without
 * it takes it away again.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->say('table_schema = current_schema()', "table_schema = 'public'");
        $this->each('SET search_path = pg_catalog, public, pg_temp');
    }

    public function down(): void
    {
        $this->each('RESET search_path');
        $this->say("table_schema = 'public'", 'table_schema = current_schema()');
    }

    private function say(string $old, string $new): void
    {
        $text = (string) DB::scalar("SELECT pg_get_functiondef('payments_assert_can_go_back()'::regprocedure)");
        if (substr_count($text, $old) !== 1) {
            throw new RuntimeException('payments_assert_can_go_back does not hold the sentence that this migration changes');
        }
        DB::connection()->getPdo()->exec(str_replace($old, $new, $text));
    }

    private function each(string $change): void
    {
        $functions = DB::select("SELECT p.oid::regprocedure::text AS name FROM pg_proc p JOIN pg_language l ON l.oid = p.prolang
            WHERE p.pronamespace = 'public'::regnamespace AND p.prokind = 'f' AND (l.lanname = 'plpgsql' OR (l.lanname = 'sql' AND p.provolatile <> 'i'))
              AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_proc'::regclass AND d.objid = p.oid AND d.deptype = 'e')");
        foreach ($functions as $function) {
            DB::statement("ALTER FUNCTION {$function->name} {$change}");
        }
    }
};
