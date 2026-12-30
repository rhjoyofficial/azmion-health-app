<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The AI tables as the drafts need them (plan-WP-20 "Database first", 020000; decisions 5, 6, 9, 12, 14, 18 and 23).
 *
 * - ai_vendors: a company outside is never active without the name of its contract, and no vendor changes key or kind (else a company
 *   could be renamed into one of our own).
 * - ai_jobs: the switch it hangs on, version, cost, time and tries; ONE open task for one thing. The guard gives a company outside
 *   evaluation clips only, also when a task is handed over later; a finished task never changes. `error` holds a code of small letters,
 *   so no word of a patient can stand there.
 * - ai_usage_days: numbers of one Dhaka day. No person in them, so they stay when the tasks are gone.
 * - ai_drafts: the doctor it was made for; one ready draft for a consult and a kind; words are never changed, only deleted.
 * - ai_draft_items: a line names its source or carries the mark that it has none (FR-AID-06, T40).
 * - ai_draft_diffs: what the doctor changed holds health words, so it is locked now (`diff` was open text).
 * - transcript_segments: a live line and a line of the recording may carry the same number.
 *
 * No Action wrote these tables before, so up() expects them without tasks, drafts and comparisons.
 */
return new class extends Migration
{
    private const string OLD_KINDS = "('pre_visit_brief','live_transcript','soap_draft','rx_draft','care_plan_draft','ocr','voice_note_summary',
        'patient_chat_answer','doctor_finder','report_readback','triage')";

    private const string NEW_KINDS = "('pre_visit_brief','transcribe_track','live_transcript','soap_draft','rx_draft','care_plan_draft','ocr',
        'voice_note_summary','patient_chat_answer','doctor_finder','report_readback','triage','evaluation')";

    /** The switch in the settings a task hangs on; `evaluation` and the try of the office hang on none. */
    private const string CAPABILITIES = "('doctor.brief','doctor.voice_note_summary','doctor.drafts','doctor.live_transcript','doctor.live_prompts',
        'vault.ocr','helper.general_info','helper.doctor_finder','helper.report_reader','helper.medicine_explainer','helper.triage','evaluation')";

    public function up(): void
    {
        $this->stopOverRows(['ai_jobs', 'ai_drafts', 'ai_draft_diffs'], 'stops: these tables were not in use before');

        $kinds = self::NEW_KINDS;
        $capabilities = self::CAPABILITIES;
        DB::unprepared(<<<SQL
            ALTER TABLE ai_vendors
                ADD COLUMN terms_ref text NULL,
                ADD CONSTRAINT ai_vendors_external_terms_check CHECK (kind <> 'external' OR NOT is_active OR coalesce(terms_ref, '') ~ '[^[:space:]]');

            ALTER TABLE ai_jobs
                ADD COLUMN capability text NOT NULL,
                ADD COLUMN prompt_version text NULL,
                ADD COLUMN input_hash bytea NULL,
                ADD COLUMN cost_usd_micros bigint NOT NULL DEFAULT 0,
                ADD COLUMN latency_ms integer NULL,
                ADD COLUMN runs smallint NOT NULL DEFAULT 0,
                DROP CONSTRAINT ai_jobs_kind_check,
                ADD CONSTRAINT ai_jobs_kind_check CHECK (kind IN {$kinds}),
                ADD CONSTRAINT ai_jobs_capability_check CHECK (capability IN {$capabilities}),
                ADD CONSTRAINT ai_jobs_error_check CHECK (error ~ '^[a-z][a-z0-9_]{0,39}$'),
                ADD CONSTRAINT ai_jobs_input_hash_check CHECK (octet_length(input_hash) = 32),
                ADD CONSTRAINT ai_jobs_cost_check CHECK (cost_usd_micros >= 0),
                ADD CONSTRAINT ai_jobs_latency_check CHECK (latency_ms >= 0),
                ADD CONSTRAINT ai_jobs_runs_check CHECK (runs >= 0),
                ADD CONSTRAINT ai_jobs_subject_needed_check CHECK (subject_id IS NOT NULL);
            -- Q: is a task open for this thing (and never two).
            CREATE UNIQUE INDEX ai_jobs_one_open_unique ON ai_jobs (subject_type, subject_id, kind) WHERE status IN ('queued','running');
            -- Q: the oldest open tasks. With the state in front of the time it could not give them in their order.
            DROP INDEX ai_jobs_open_index;
            CREATE INDEX ai_jobs_open_index ON ai_jobs (created_at) WHERE status IN ('queued','running');

            CREATE TABLE ai_usage_days (
                day date NOT NULL,
                capability text NOT NULL,
                vendor_id uuid NOT NULL,
                jobs integer NOT NULL DEFAULT 0,
                failed integer NOT NULL DEFAULT 0,
                audio_seconds bigint NOT NULL DEFAULT 0,
                input_tokens bigint NOT NULL DEFAULT 0,
                output_tokens bigint NOT NULL DEFAULT 0,
                cost_usd_micros bigint NOT NULL DEFAULT 0,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                -- Q: the cost of today and of a month.
                CONSTRAINT ai_usage_days_pkey PRIMARY KEY (day, capability, vendor_id),
                CONSTRAINT ai_usage_days_vendor_id_foreign FOREIGN KEY (vendor_id) REFERENCES ai_vendors (id) ON DELETE RESTRICT,
                CONSTRAINT ai_usage_days_capability_check CHECK (capability IN {$capabilities}),
                CONSTRAINT ai_usage_days_counts_check CHECK (jobs >= 0 AND failed BETWEEN 0 AND jobs AND audio_seconds >= 0
                    AND input_tokens >= 0 AND output_tokens >= 0 AND cost_usd_micros >= 0)
            );
            CREATE INDEX ai_usage_days_vendor_id_index ON ai_usage_days (vendor_id);

            ALTER TABLE ai_drafts
                ADD COLUMN for_doctor_id uuid NULL,
                ADD COLUMN input_hash bytea NULL,
                ADD COLUMN words_deleted_at timestamptz(6) NULL,
                ALTER COLUMN content_enc DROP NOT NULL,
                ADD CONSTRAINT ai_drafts_for_doctor_id_foreign FOREIGN KEY (for_doctor_id) REFERENCES doctors (id) ON DELETE RESTRICT,
                ADD CONSTRAINT ai_drafts_for_doctor_check CHECK (
                    kind NOT IN ('pre_visit_brief','soap','prescription','care_plan') OR for_doctor_id IS NOT NULL),
                ADD CONSTRAINT ai_drafts_input_hash_check CHECK (octet_length(input_hash) = 32),
                ADD CONSTRAINT ai_drafts_words_check CHECK ((content_enc IS NULL) = (words_deleted_at IS NOT NULL));
            CREATE INDEX ai_drafts_for_doctor_id_index ON ai_drafts (for_doctor_id);
            CREATE UNIQUE INDEX ai_drafts_one_ready_unique ON ai_drafts (consult_id, kind) WHERE status = 'ready' AND consult_id IS NOT NULL;
            -- Q: words that are too old (every night).
            CREATE INDEX ai_drafts_words_due_index ON ai_drafts (created_at) WHERE content_enc IS NOT NULL;

            ALTER TABLE ai_draft_items
                ADD COLUMN structured_enc text NULL,
                ADD COLUMN flags text[] NOT NULL DEFAULT '{}',
                ADD COLUMN source_type text NULL,
                ADD COLUMN source_id uuid NULL,
                ADD COLUMN decided_at timestamptz(6) NULL,
                ADD CONSTRAINT ai_draft_items_flags_check CHECK (
                    flags <@ ARRAY['no_source','not_in_list','not_allowed','warning','missing_part']::text[]),
                ADD CONSTRAINT ai_draft_items_source_pair_check CHECK ((source_type IS NULL) = (source_id IS NULL)),
                ADD CONSTRAINT ai_draft_items_source_type_check CHECK (source_type ~ '^[a-z][a-z_]{0,39}$'),
                ADD CONSTRAINT ai_draft_items_source_check CHECK (
                    cardinality(source_segment_ids) > 0 OR source_id IS NOT NULL OR 'no_source' = ANY (flags)),
                ADD CONSTRAINT ai_draft_items_decided_check CHECK ((decision IS NULL) = (decided_at IS NULL));

            ALTER TABLE ai_draft_diffs DROP COLUMN diff, ADD COLUMN diff_enc text NULL;

            ALTER TABLE transcript_segments
                ADD COLUMN origin text NOT NULL DEFAULT 'after_call',
                ADD COLUMN recording_track_id uuid NULL,
                ADD CONSTRAINT transcript_segments_origin_check CHECK (origin IN ('live','after_call')),
                ADD CONSTRAINT transcript_segments_recording_track_id_foreign FOREIGN KEY (recording_track_id)
                    REFERENCES recording_tracks (id) ON DELETE SET NULL,
                DROP CONSTRAINT transcript_segments_participant_seq_unique,
                ADD CONSTRAINT transcript_segments_participant_origin_seq_unique UNIQUE (call_participant_id, origin, seq);
            CREATE INDEX transcript_segments_recording_track_id_index ON transcript_segments (recording_track_id);
            -- Q: lines that are too old. They stand on the disk in the order of time, so a BRIN is enough and stays tiny.
            CREATE INDEX transcript_segments_created_brin ON transcript_segments USING brin (created_at) WITH (pages_per_range = 32);
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION ai_vendors_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF (NEW.key, NEW.kind) IS DISTINCT FROM (OLD.key, OLD.kind) THEN
                    RAISE EXCEPTION 'ai vendor %: key and kind never change', OLD.key USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER ai_vendors_guard BEFORE UPDATE ON ai_vendors FOR EACH ROW EXECUTE FUNCTION ai_vendors_guard();

            -- Reads the kind of the vendor without a lock: it never changes (ai_vendors_guard).
            CREATE OR REPLACE FUNCTION ai_jobs_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    IF OLD.status IN ('succeeded','failed','unavailable','switched_off') THEN
                        RAISE EXCEPTION 'ai job %: a finished job never changes', OLD.id USING ERRCODE = 'restrict_violation';
                    END IF;
                    IF OLD.status = 'running' AND NEW.status = 'queued' THEN
                        RAISE EXCEPTION 'ai job %: a running job does not go back', OLD.id USING ERRCODE = 'restrict_violation';
                    END IF;
                    IF (NEW.kind, NEW.capability, NEW.subject_type, NEW.subject_id, NEW.consult_id)
                        IS DISTINCT FROM (OLD.kind, OLD.capability, OLD.subject_type, OLD.subject_id, OLD.consult_id) THEN
                        RAISE EXCEPTION 'ai job %: kind and subject never change', OLD.id USING ERRCODE = 'restrict_violation';
                    END IF;
                END IF;
                IF NEW.kind <> 'evaluation' AND EXISTS (SELECT 1 FROM ai_vendors WHERE id = NEW.vendor_id AND kind = 'external') THEN
                    RAISE EXCEPTION 'ai job %: an outside company gets evaluation clips only', NEW.id USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER ai_jobs_guard BEFORE INSERT OR UPDATE ON ai_jobs FOR EACH ROW EXECUTE FUNCTION ai_jobs_guard();

            CREATE OR REPLACE FUNCTION ai_drafts_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF (NEW.consult_id, NEW.person_id, NEW.kind, NEW.ai_job_id, NEW.for_doctor_id, NEW.input_hash)
                        IS DISTINCT FROM (OLD.consult_id, OLD.person_id, OLD.kind, OLD.ai_job_id, OLD.for_doctor_id, OLD.input_hash)
                    OR (NEW.content_enc IS NOT NULL AND NEW.content_enc IS DISTINCT FROM OLD.content_enc) THEN
                    RAISE EXCEPTION 'ai draft %: the words of a draft never change, they are only deleted', OLD.id USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER ai_drafts_guard BEFORE UPDATE ON ai_drafts FOR EACH ROW EXECUTE FUNCTION ai_drafts_guard();
            SQL);
    }

    /** Words, numbers and guards would be lost, so it goes back only while nothing stands in the tables. */
    public function down(): void
    {
        $this->stopOverRows(['ai_jobs', 'ai_drafts', 'transcript_segments', 'ai_usage_days'], 'does not go back: words or numbers would be lost');

        $kinds = self::OLD_KINDS;
        DB::unprepared(<<<SQL
            DROP TRIGGER ai_drafts_guard ON ai_drafts;
            DROP TRIGGER ai_jobs_guard ON ai_jobs;
            DROP TRIGGER ai_vendors_guard ON ai_vendors;
            DROP FUNCTION ai_drafts_guard();
            DROP FUNCTION ai_jobs_guard();
            DROP FUNCTION ai_vendors_guard();

            DROP INDEX transcript_segments_created_brin;
            ALTER TABLE transcript_segments
                DROP CONSTRAINT transcript_segments_participant_origin_seq_unique,
                DROP COLUMN origin,
                DROP COLUMN recording_track_id,
                ADD CONSTRAINT transcript_segments_participant_seq_unique UNIQUE (call_participant_id, seq);

            ALTER TABLE ai_draft_diffs DROP COLUMN diff_enc, ADD COLUMN diff jsonb NOT NULL;

            ALTER TABLE ai_draft_items
                DROP CONSTRAINT ai_draft_items_source_check,
                DROP COLUMN structured_enc,
                DROP COLUMN flags,
                DROP COLUMN source_type,
                DROP COLUMN source_id,
                DROP COLUMN decided_at;

            DROP INDEX ai_drafts_one_ready_unique;
            DROP INDEX ai_drafts_words_due_index;
            ALTER TABLE ai_drafts
                DROP CONSTRAINT ai_drafts_words_check,
                DROP CONSTRAINT ai_drafts_for_doctor_check,
                DROP COLUMN for_doctor_id,
                DROP COLUMN input_hash,
                DROP COLUMN words_deleted_at,
                ALTER COLUMN content_enc SET NOT NULL;

            DROP TABLE ai_usage_days;

            DROP INDEX ai_jobs_open_index;
            CREATE INDEX ai_jobs_open_index ON ai_jobs (status, created_at) WHERE status IN ('queued','running');
            DROP INDEX ai_jobs_one_open_unique;
            ALTER TABLE ai_jobs
                DROP CONSTRAINT ai_jobs_subject_needed_check,
                DROP CONSTRAINT ai_jobs_error_check,
                DROP CONSTRAINT ai_jobs_kind_check,
                ADD CONSTRAINT ai_jobs_kind_check CHECK (kind IN {$kinds}),
                DROP COLUMN capability,
                DROP COLUMN prompt_version,
                DROP COLUMN input_hash,
                DROP COLUMN cost_usd_micros,
                DROP COLUMN latency_ms,
                DROP COLUMN runs;

            ALTER TABLE ai_vendors DROP CONSTRAINT ai_vendors_external_terms_check, DROP COLUMN terms_ref;
            SQL);
    }

    /** @param list<string> $tables */
    private function stopOverRows(array $tables, string $why): void
    {
        $filled = array_values(array_filter($tables, static fn (string $table): bool => DB::table($table)->exists()));
        if ($filled !== []) {
            throw new RuntimeException("2026_12_29_020000 {$why}. Rows stand in: ".implode(', ', $filled).'. On a local database run sample:reset first.');
        }
    }
};
