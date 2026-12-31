<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * plan-WP-21 decision 24. A complaint keeps the talks with the helper that its writer wrote, and those about the person it names. Whoever files
 * one or opens it again changes the rows of these talks, the ones the night locks before it deletes (EndOldTalksJob): one of the two waits for
 * the other at every isolation level, whatever code writes the complaint. Only closed talks are ever deleted. The name begins small, so it fires
 * after the foreign keys. Recordings do the same (016010).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION old_talks_needed_by_complaint() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM 1 FROM ai_chat_sessions WHERE closed_at IS NOT NULL AND (person_id = NEW.person_id OR user_id = NEW.raised_by) ORDER BY id FOR NO KEY UPDATE;
                UPDATE ai_chat_sessions SET updated_at = updated_at WHERE closed_at IS NOT NULL AND (person_id = NEW.person_id OR user_id = NEW.raised_by);
                RETURN NULL;
            END;
            $$;
            CREATE TRIGGER old_talk_needed AFTER INSERT OR UPDATE OF status, person_id, raised_by ON complaints
                FOR EACH ROW EXECUTE FUNCTION old_talks_needed_by_complaint();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER old_talk_needed ON complaints;
            DROP FUNCTION old_talks_needed_by_complaint();
            SQL);
    }
};
