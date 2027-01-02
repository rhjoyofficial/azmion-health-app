<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * plan-WP-25 decision 25 (CR-22): a file that is kept as it came goes to nobody before the scanner found it clean. The state stands in the row
 * of the file, so no second table can forget one, and a row that says nothing waits.
 *
 * Rows of before: what came from outside waits and is scanned by the job of every minute, in small steps; what we made is not needed.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE files
                ADD COLUMN scan_state text NOT NULL DEFAULT 'not_needed',
                ADD COLUMN scan_next_at timestamptz(6) NULL,
                ADD COLUMN scan_tries smallint NOT NULL DEFAULT 0,
                ADD COLUMN scanned_at timestamptz(6) NULL,
                ADD COLUMN scan_signatures text NULL,
                ADD COLUMN scan_signatures_at timestamptz(6) NULL,
                ADD COLUMN scan_found text NULL;

            UPDATE files SET scan_state = 'waiting', scan_next_at = now()
                WHERE (bucket = 'vault' AND mime NOT IN ('image/jpeg', 'image/png')) OR (bucket = 'clinical-docs' AND object_key LIKE 'bank-files/%');

            ALTER TABLE files
                ALTER COLUMN scan_state SET DEFAULT 'waiting',
                ALTER COLUMN scan_next_at SET DEFAULT now(),
                ADD CONSTRAINT files_scan_state_check CHECK (scan_state IN ('not_needed','waiting','clean','refused','unchecked')),
                ADD CONSTRAINT files_scan_waits_check CHECK ((scan_state = 'waiting') = (scan_next_at IS NOT NULL)),
                -- Who gives a verdict says when, and with which signatures of which day.
                ADD CONSTRAINT files_scan_verdict_check CHECK (scan_state NOT IN ('clean','refused','unchecked') OR num_nulls(scanned_at, scan_signatures, scan_signatures_at) = 0),
                ADD CONSTRAINT files_scan_found_check CHECK ((scan_state IN ('refused','unchecked')) = (scan_found IS NOT NULL)),
                ADD CONSTRAINT files_scan_tries_check CHECK (scan_tries >= 0);

            -- Q: ScanWaitingFilesJob, every minute.
            CREATE INDEX files_scan_waiting_index ON files (scan_next_at, id) WHERE scan_state = 'waiting' AND deleted_at IS NULL;
            -- Q: EndRefusedFilesJob, every night.
            CREATE INDEX files_scan_refused_index ON files (scanned_at, id) WHERE scan_state IN ('refused','unchecked') AND deleted_at IS NULL;

            -- Refused and unchecked are for good, and nothing from outside becomes ours, or the other way round.
            CREATE OR REPLACE FUNCTION files_scan_moves() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp AS $fn$
            BEGIN
                IF OLD.scan_state IN ('not_needed', 'refused', 'unchecked') OR NEW.scan_state = 'not_needed' THEN
                    RAISE EXCEPTION 'file %: the scan does not go from % to % (files_scan_moves)', OLD.id, OLD.scan_state, NEW.scan_state USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $fn$;
            CREATE TRIGGER files_scan_moves BEFORE UPDATE OF scan_state ON files
                FOR EACH ROW WHEN (OLD.scan_state IS DISTINCT FROM NEW.scan_state) EXECUTE FUNCTION files_scan_moves();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS files_scan_moves ON files;
            DROP FUNCTION IF EXISTS files_scan_moves();
            ALTER TABLE files
                DROP COLUMN scan_state, DROP COLUMN scan_next_at, DROP COLUMN scan_tries, DROP COLUMN scanned_at,
                DROP COLUMN scan_signatures, DROP COLUMN scan_signatures_at, DROP COLUMN scan_found;
            SQL);
    }
};
