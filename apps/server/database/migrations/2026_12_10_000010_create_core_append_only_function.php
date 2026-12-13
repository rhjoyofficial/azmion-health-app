<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * One shared trigger function for every APPEND-ONLY table (NFR-09, spec/02). A table opts in with:
 *   CREATE TRIGGER <table>_append_only BEFORE UPDATE OR DELETE ON <table>
 *     FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
 * It refuses for every database user, the owner included. Old months leave only by partition detach + drop.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION core_refuse_change() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'append-only table %: % refused', TG_TABLE_NAME, TG_OP
                    USING ERRCODE = 'restrict_violation';
            END;
            $$;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION IF EXISTS core_refuse_change()');
    }
};
