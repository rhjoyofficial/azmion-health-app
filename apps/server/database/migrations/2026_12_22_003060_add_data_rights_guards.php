<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * plan-WP-08 decisions 29 and 30: the life of a data-rights request and the export download count.
 *
 * - Status `cancelled`, reachable from every open status (received, in_progress, waiting_patient); the five statuses
 *   on main at a04e5b0 stay. A BEFORE UPDATE trigger allows only received -> in_progress -> waiting_patient | done |
 *   refused, waiting_patient -> in_progress, and open -> cancelled. A closed request (done, refused, cancelled) is
 *   evidence: nothing changes after it, except that an erasure clears details_enc (free text may name the person,
 *   decision 33). closed_at is set on entering a closed status.
 * - origin: made by the person or a manager (request), born from a tick-1 withdrawal (consent_withdrawal), or opened
 *   by operations for a removed dependant (operations).
 * - One open export and one open deletion per person (partial UNIQUE).
 * - export_jobs.download_count (taken by one conditional UPDATE per download) and the index of the hourly prune.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE data_rights_requests
                DROP CONSTRAINT data_rights_requests_status_check,
                ADD CONSTRAINT data_rights_requests_status_check CHECK (status IN
                    ('received','in_progress','waiting_patient','done','refused','cancelled')),
                ADD COLUMN origin text NOT NULL DEFAULT 'request',
                ADD CONSTRAINT data_rights_requests_origin_check CHECK (origin IN ('request','consent_withdrawal','operations'));
            CREATE UNIQUE INDEX data_rights_requests_open_unique ON data_rights_requests (person_id, type)
                WHERE status IN ('received','in_progress','waiting_patient') AND type IN ('export','deletion');

            CREATE OR REPLACE FUNCTION data_rights_requests_transition_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                closed text[] := ARRAY['done','refused','cancelled'];
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    IF OLD.status = ANY (closed) THEN
                        IF (to_jsonb(NEW) - ARRAY['details_enc','updated_at']) IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['details_enc','updated_at'])
                           OR (NEW.details_enc IS DISTINCT FROM OLD.details_enc AND NEW.details_enc IS NOT NULL) THEN
                            RAISE EXCEPTION 'data rights request % is % and cannot change (data_rights_requests_transition_guard)', OLD.id, OLD.status
                                USING ERRCODE = 'restrict_violation';
                        END IF;
                        RETURN NEW;
                    END IF;
                    IF NEW.status IS DISTINCT FROM OLD.status AND NOT (
                        (OLD.status = 'received' AND NEW.status IN ('in_progress','cancelled'))
                        OR (OLD.status = 'in_progress' AND NEW.status IN ('waiting_patient','done','refused','cancelled'))
                        OR (OLD.status = 'waiting_patient' AND NEW.status IN ('in_progress','cancelled'))) THEN
                        RAISE EXCEPTION 'data rights request % cannot go from % to % (data_rights_requests_transition_guard)', OLD.id, OLD.status, NEW.status
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                END IF;
                IF NEW.status = ANY (closed) AND NEW.closed_at IS NULL THEN
                    NEW.closed_at := now();
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER data_rights_requests_transition_guard BEFORE INSERT OR UPDATE ON data_rights_requests
                FOR EACH ROW EXECUTE FUNCTION data_rights_requests_transition_guard();

            ALTER TABLE export_jobs
                ADD COLUMN download_count integer NOT NULL DEFAULT 0,
                ADD CONSTRAINT export_jobs_download_count_check CHECK (download_count >= 0);
            -- Q: PruneExportsJob (ready exports past expires_at).
            CREATE INDEX export_jobs_expires_ready_index ON export_jobs (expires_at) WHERE status = 'ready';
            SQL);
    }

    public function down(): void
    {
        // Cancelled requests cannot meet the main a04e5b0 list: they go, with their data.
        DB::unprepared(<<<'SQL'
            DROP INDEX IF EXISTS export_jobs_expires_ready_index;
            ALTER TABLE export_jobs
                DROP CONSTRAINT IF EXISTS export_jobs_download_count_check,
                DROP COLUMN IF EXISTS download_count;
            DROP TRIGGER IF EXISTS data_rights_requests_transition_guard ON data_rights_requests;
            DROP FUNCTION IF EXISTS data_rights_requests_transition_guard();
            DROP INDEX IF EXISTS data_rights_requests_open_unique;
            DELETE FROM data_rights_requests WHERE status = 'cancelled';
            ALTER TABLE data_rights_requests
                DROP CONSTRAINT IF EXISTS data_rights_requests_origin_check,
                DROP COLUMN IF EXISTS origin,
                DROP CONSTRAINT data_rights_requests_status_check,
                ADD CONSTRAINT data_rights_requests_status_check CHECK (status IN
                    ('received','in_progress','waiting_patient','done','refused'));
            SQL);
    }
};
