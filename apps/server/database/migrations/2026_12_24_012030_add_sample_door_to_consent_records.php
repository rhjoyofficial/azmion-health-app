<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * consent_records stays append-only, with one door (plan-WP-12, sample data; the way of plan-WP-11 decision 49). A yes to a consult
 * names the consult and the consult names it, both RESTRICT, so a sample consult somebody said yes to could never be taken away,
 * and with it its booking and its doctor. While the reset of sample data has its flag on, a row may be deleted when it names a
 * consult and its PERSON is a sample. A sample doctor is not enough: the yes of a real person stays. The consent at the sign-up,
 * to a caregiver or to a family names no consult and stays as well. No row ever changes, and the table is never emptied.
 *
 * Whoever deletes such a row deletes its consult in the same statement: the two links are asked at the end of it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION consent_records_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' AND coalesce(current_setting('dorodi.sample_reset', true), '') = 'on' AND OLD.consult_id IS NOT NULL
                   AND EXISTS (SELECT 1 FROM persons p WHERE p.id = OLD.person_id AND p.is_sample) THEN
                    RETURN OLD;
                END IF;
                RAISE EXCEPTION 'append-only table %: % refused', TG_TABLE_NAME, TG_OP USING ERRCODE = 'restrict_violation';
            END;
            $$;
            DROP TRIGGER consent_records_append_only ON consent_records;
            CREATE TRIGGER consent_records_append_only BEFORE UPDATE OR DELETE ON consent_records
                FOR EACH ROW EXECUTE FUNCTION consent_records_guard();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER consent_records_append_only ON consent_records;
            CREATE TRIGGER consent_records_append_only BEFORE UPDATE OR DELETE ON consent_records
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            DROP FUNCTION consent_records_guard();
            SQL);
    }
};
