<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The nightly deletion (plan-WP-25 decisions 7 to 10).
 *
 * - retention_runs: one row for each run of a rule: what was due, what a legal hold kept, what went. Its id is the job_run_id in
 *   deletion_logs. One running row for each rule (the unique index); only a run that was stopped by the brake can be released.
 * - Three append-only tables get one door each, for the rule that ends their years: health_video_events, recording_access_logs and
 *   call_messages. The rule sets a flag for its transaction, and the guard asks once more: the flag, an age that no setting can go
 *   below, and for call_messages no legal hold on the patient. The door of the sample reset stays as it was.
 * - service_checks: the fixed list of names becomes a format, because the modules bring checks of their own.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE retention_runs (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                rule text NOT NULL,
                setting text NOT NULL,
                rule_value text NOT NULL,
                status text NOT NULL,
                started_at timestamptz(6) NOT NULL,
                seen_at timestamptz(6) NOT NULL,
                finished_at timestamptz(6) NULL,
                total bigint NOT NULL DEFAULT 0,
                due bigint NOT NULL DEFAULT 0,
                held bigint NOT NULL DEFAULT 0,
                deleted bigint NOT NULL DEFAULT 0,
                files bigint NOT NULL DEFAULT 0,
                reason text NULL,
                released_by uuid NULL,
                released_at timestamptz(6) NULL,
                release_reason text NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT retention_runs_released_by_foreign FOREIGN KEY (released_by) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT retention_runs_rule_check CHECK (rule ~ '^[a-z][a-z_]*\.[a-z][a-z_]*$'),
                CONSTRAINT retention_runs_status_check CHECK (status IN ('counted','running','done','stopped','failed')),
                CONSTRAINT retention_runs_finished_check CHECK ((status = 'running') = (finished_at IS NULL)),
                CONSTRAINT retention_runs_counts_check CHECK (due >= 0 AND held >= 0 AND total >= 0 AND files >= 0 AND deleted BETWEEN 0 AND due),
                CONSTRAINT retention_runs_only_counted_check CHECK (status NOT IN ('counted','stopped') OR deleted = 0),
                CONSTRAINT retention_runs_reason_check CHECK (
                    (reason IS NULL OR reason ~ '^[a-z][a-z_]{1,30}$') AND (status NOT IN ('stopped','failed') OR reason IS NOT NULL)),
                CONSTRAINT retention_runs_release_check CHECK (
                    num_nulls(released_by, released_at, release_reason) IN (0, 3) AND (released_at IS NULL OR status <> 'counted')
                    AND (release_reason IS NULL OR char_length(release_reason) BETWEEN 10 AND 500))
            );
            CREATE UNIQUE INDEX retention_runs_one_running_unique ON retention_runs (rule) WHERE status = 'running';
            -- Q: the last runs of a rule; was this value counted before.
            CREATE INDEX retention_runs_rule_started_index ON retention_runs (rule, started_at DESC);
            -- Q: the page, newest first.
            CREATE INDEX retention_runs_started_index ON retention_runs (started_at DESC, id DESC);
            CREATE INDEX retention_runs_released_by_index ON retention_runs (released_by);

            -- Q: what was deleted of a person; what one run took.
            DROP INDEX deletion_logs_person_id_index;
            CREATE INDEX deletion_logs_person_deleted_index ON deletion_logs (person_id, deleted_at DESC);
            CREATE INDEX deletion_logs_job_run_index ON deletion_logs (job_run_id);
            -- Q: the page of deletions, newest first; the same by rule; the different rules.
            CREATE INDEX deletion_logs_deleted_index ON deletion_logs (deleted_at DESC, id DESC);
            CREATE INDEX deletion_logs_rule_index ON deletion_logs (rule_key, deleted_at DESC);

            -- Q: what is past its time (the rules).
            CREATE INDEX device_sessions_revoked_index ON device_sessions (revoked_at) WHERE revoked_at IS NOT NULL;
            CREATE INDEX service_checks_checked_index ON service_checks (checked_at);
            CREATE INDEX fraud_signals_created_index ON fraud_signals (created_at);
            CREATE INDEX recording_access_logs_started_index ON recording_access_logs (started_at);

            ALTER TABLE service_checks DROP CONSTRAINT service_checks_service_check,
                ADD CONSTRAINT service_checks_service_check CHECK (service ~ '^[a-z][a-z0-9_]{1,40}$');

            CREATE OR REPLACE FUNCTION health_video_events_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' AND coalesce(current_setting('dorodi.video_events_retention', true), '') = 'on'
                   AND OLD.occurred_at < now() - interval '30 days' THEN
                    RETURN OLD;
                END IF;
                RAISE EXCEPTION 'append-only table %: % refused', TG_TABLE_NAME, TG_OP USING ERRCODE = 'restrict_violation';
            END;
            $$;
            DROP TRIGGER health_video_events_append_only ON health_video_events;
            CREATE TRIGGER health_video_events_append_only BEFORE UPDATE OR DELETE ON health_video_events
                FOR EACH ROW EXECUTE FUNCTION health_video_events_guard();

            CREATE OR REPLACE FUNCTION recording_access_logs_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'UPDATE' AND OLD.ended_at IS NULL AND NEW.ended_at IS NOT NULL
                   AND (to_jsonb(NEW) - 'ended_at') = (to_jsonb(OLD) - 'ended_at') THEN
                    RETURN NEW;
                END IF;
                IF TG_OP = 'DELETE' AND coalesce(current_setting('dorodi.recording_log_retention', true), '') = 'on'
                   AND OLD.started_at < now() - interval '1 year' THEN
                    RETURN OLD;
                END IF;
                RAISE EXCEPTION 'append-only table %: % refused (only ended_at may be written once)', TG_TABLE_NAME, TG_OP
                    USING ERRCODE = 'restrict_violation';
            END;
            $$;

            CREATE OR REPLACE FUNCTION call_messages_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' AND coalesce(current_setting('dorodi.sample_reset', true), '') = 'on'
                   AND EXISTS (SELECT 1 FROM consults c JOIN persons p ON p.id = c.person_id WHERE c.id = OLD.consult_id AND p.is_sample) THEN
                    RETURN OLD;
                END IF;
                IF TG_OP = 'DELETE' AND coalesce(current_setting('dorodi.call_messages_retention', true), '') = 'on'
                   AND OLD.sent_at < now() - interval '5 years'
                   AND NOT EXISTS (SELECT 1 FROM consults c JOIN legal_holds h ON h.released_at IS NULL
                        AND (h.person_id = c.person_id OR h.consult_id IN (SELECT o.id FROM consults o WHERE o.person_id = c.person_id)) WHERE c.id = OLD.consult_id) THEN
                    RETURN OLD;
                END IF;
                RAISE EXCEPTION 'append-only table %: % refused', TG_TABLE_NAME, TG_OP USING ERRCODE = 'restrict_violation';
            END;
            $$;
            SQL);
    }

    /** What the rules deleted stays deleted; the names of service checks go back only when all of them stand in the old list. */
    public function down(): void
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
            CREATE OR REPLACE FUNCTION recording_access_logs_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'UPDATE' AND OLD.ended_at IS NULL AND NEW.ended_at IS NOT NULL
                   AND (to_jsonb(NEW) - 'ended_at') = (to_jsonb(OLD) - 'ended_at') THEN
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'append-only table %: % refused (only ended_at may be written once)', TG_TABLE_NAME, TG_OP
                    USING ERRCODE = 'restrict_violation';
            END;
            $$;
            DROP TRIGGER health_video_events_append_only ON health_video_events;
            CREATE TRIGGER health_video_events_append_only BEFORE UPDATE OR DELETE ON health_video_events
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            DROP FUNCTION health_video_events_guard();
            ALTER TABLE service_checks DROP CONSTRAINT service_checks_service_check,
                ADD CONSTRAINT service_checks_service_check CHECK (service IN
                    ('web','api','reverb','livekit','egress','ai','postgres','redis','storage','queue'));
            DROP INDEX recording_access_logs_started_index, fraud_signals_created_index, service_checks_checked_index, device_sessions_revoked_index,
                deletion_logs_rule_index, deletion_logs_deleted_index, deletion_logs_job_run_index, deletion_logs_person_deleted_index;
            CREATE INDEX deletion_logs_person_id_index ON deletion_logs (person_id);
            DROP TABLE retention_runs;
            SQL);
    }
};
