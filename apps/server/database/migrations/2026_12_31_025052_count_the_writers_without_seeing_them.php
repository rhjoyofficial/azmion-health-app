<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Hardening of the database, 3 of 4. The copy of the night waits for a moment in which nobody writes (QuietMoment), and needs to know about the
 * sessions of everybody for it. The account of the app had the right pg_read_all_stats for that, which also shows the words of every query
 * that runs. This function gives back one number and nothing else. It works with the rights of the owner, and RuntimeAccount::settle() says who
 * may call it.
 *
 * An owner who may not see the other sessions would count none and call every moment a quiet one, so it stops instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION writers_now() RETURNS bigint
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp AS $$
            BEGIN
                IF NOT pg_has_role(current_user, 'pg_read_all_stats', 'USAGE') THEN
                    RAISE EXCEPTION 'writers_now: its owner % may not see the other sessions', current_user USING ERRCODE = 'insufficient_privilege';
                END IF;
                RETURN (SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND backend_xid IS NOT NULL);
            END;
            $$;
            REVOKE ALL ON FUNCTION writers_now() FROM PUBLIC;
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION writers_now()');
    }
};
