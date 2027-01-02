<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * A report as a file (plan-WP-24 decisions 8 and 11): its shape, the one moment its rows and its sum speak of, why none was made, and what
 * was asked for as one hash. No row of the kind `admin_report` was ever written before this.
 *
 * - export_jobs_report_check: a report names no person, and always has its shape and its hash. The copy of the own data stays as it was.
 * - export_jobs_one_report_unique: the same question of the same person is made once at a time; a second order gets the first.
 * - export_jobs_failed_reason_check: a short code, never a sentence, so no name and no error text of the database stands in it.
 * - export_jobs_report_frozen: who asked and what was asked never change. The right is asked again from exactly these when the file is
 *   made and when it is taken.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE export_jobs
                ADD COLUMN format text NULL,
                ADD COLUMN as_of timestamptz(6) NULL,
                ADD COLUMN failed_reason text NULL,
                ADD COLUMN params_hash bytea NULL,
                ADD CONSTRAINT export_jobs_format_check CHECK (format IN ('csv','xlsx')),
                ADD CONSTRAINT export_jobs_params_hash_check CHECK (octet_length(params_hash) = 32),
                ADD CONSTRAINT export_jobs_failed_reason_check CHECK (failed_reason IS NULL OR (status = 'failed' AND failed_reason ~ '^[a-z][a-z_]{0,40}$')),
                ADD CONSTRAINT export_jobs_report_check CHECK (kind <> 'admin_report' OR (person_id IS NULL AND format IS NOT NULL AND params_hash IS NOT NULL));

            CREATE UNIQUE INDEX export_jobs_one_report_unique ON export_jobs (requested_by, params_hash)
                WHERE status IN ('queued','running') AND kind = 'admin_report';

            CREATE OR REPLACE FUNCTION export_jobs_report_frozen() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF (NEW.kind, NEW.requested_by, NEW.params, NEW.params_hash, NEW.format) IS DISTINCT FROM (OLD.kind, OLD.requested_by, OLD.params, OLD.params_hash, OLD.format) THEN
                    RAISE EXCEPTION 'export % : a report keeps who asked and what was asked', OLD.id USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER export_jobs_report_frozen BEFORE UPDATE ON export_jobs
                FOR EACH ROW WHEN (OLD.kind = 'admin_report') EXECUTE FUNCTION export_jobs_report_frozen();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER export_jobs_report_frozen ON export_jobs;
            DROP FUNCTION export_jobs_report_frozen();
            DROP INDEX export_jobs_one_report_unique;
            ALTER TABLE export_jobs
                DROP CONSTRAINT export_jobs_report_check,
                DROP CONSTRAINT export_jobs_failed_reason_check,
                DROP CONSTRAINT export_jobs_params_hash_check,
                DROP CONSTRAINT export_jobs_format_check,
                DROP COLUMN params_hash,
                DROP COLUMN failed_reason,
                DROP COLUMN as_of,
                DROP COLUMN format;
            SQL);
    }
};
