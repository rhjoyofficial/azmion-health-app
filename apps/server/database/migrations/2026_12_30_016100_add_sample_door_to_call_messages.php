<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * call_messages stays append-only, with one door (plan-WP-16, sample data; the way of 2026_12_24_012030). A line names its consult,
 * RESTRICT, so on a practice machine one word written beside a sample consult would keep that consult, its booking and its doctor for
 * ever. While the reset of sample data has its flag on, a line may be deleted when the PATIENT of its consult is a sample. A sample
 * doctor is not enough: what was written to a real person stays. No line ever changes, and the table is never emptied.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION call_messages_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' AND coalesce(current_setting('dorodi.sample_reset', true), '') = 'on'
                   AND EXISTS (SELECT 1 FROM consults c JOIN persons p ON p.id = c.person_id WHERE c.id = OLD.consult_id AND p.is_sample) THEN
                    RETURN OLD;
                END IF;
                RAISE EXCEPTION 'append-only table %: % refused', TG_TABLE_NAME, TG_OP USING ERRCODE = 'restrict_violation';
            END;
            $$;
            DROP TRIGGER call_messages_append_only ON call_messages;
            CREATE TRIGGER call_messages_append_only BEFORE UPDATE OR DELETE ON call_messages
                FOR EACH ROW EXECUTE FUNCTION call_messages_guard();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER call_messages_append_only ON call_messages;
            CREATE TRIGGER call_messages_append_only BEFORE UPDATE OR DELETE ON call_messages
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            DROP FUNCTION call_messages_guard();
            SQL);
    }
};
