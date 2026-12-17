<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M12 The two AIs (spec/02 section 13, FR-AID-01 to 08, FR-AIP-01 to 06; plan-WP-05 group B): ai_vendors, ai_jobs,
 * transcript_segments, ai_drafts, ai_draft_items, ai_draft_diffs, ai_live_prompts, ai_chat_sessions,
 * ai_chat_messages (APPEND-ONLY).
 *
 * - transcript_segments is NOT partitioned (spec/02 M12 "not partitioned (RT-52)"; section 19 says partitioned
 *   monthly: spec conflict named in plan R21, built as the table text says), so UNIQUE (call_participant_id, seq) is
 *   the retry guard on its own. spec/02 lists bare uuids; decision 4 adds FKs: (call_participant_id, call_session_id)
 *   -> call_participants (id, call_session_id) and (call_session_id, consult_id) -> call_sessions (id, consult_id)
 *   (new UNIQUE (id, consult_id) on call_sessions, here), plus consult_id -> consults.
 * - Composite FKs (decision 5): ai_drafts (consult_id, person_id) -> consults (id, person_id) (a draft is about the
 *   consult's own patient; MATCH SIMPLE, so an OCR extract or voice-note summary without a consult is free);
 *   ai_live_prompts (ai_job_id, consult_id) -> ai_jobs (id, consult_id) (new UNIQUE on ai_jobs).
 *   ai_drafts gets UNIQUE (id, consult_id), the target of the lead's consult_notes (ai_draft_id, consult_id) FK.
 * - Cross-group columns stay plain indexed uuids; the lead adds their FKs in 001900: ai_chat_messages.doctor_chat_id
 *   (composite (doctor_chat_id, session_id) -> doctor_chats (id, ai_chat_session_id), decision 5). It must not be
 *   SET NULL: the table is append-only.
 * - Every user reference has a FK (decision 4): ai_chat_sessions.user_id RESTRICT; ai_drafts.reviewed_by_doctor_id
 *   -> doctors SET NULL. No FK by design (decision 4): ai_jobs.subject_id (polymorphic), ai_draft_diffs.final_id.
 * - ai_chat_messages is APPEND-ONLY, TRUNCATE included (decision 14). Its nullable references (ai_job_id,
 *   danger_check_id) are RESTRICT, not SET NULL: a SET NULL is an UPDATE, which the append-only trigger refuses
 *   with a confusing error. Its parent's CASCADE meets the append-only trigger: a session with messages cannot be
 *   deleted until a retention path exists (carried, like complaints in WP-04).
 * - ai_chat_sessions.highest_triage only rises (decision 12): the trigger compares OLD and NEW of the row it updates,
 *   so a writer with a stale view is refused (READ COMMITTED re-reads the newest row; REPEATABLE READ raises a
 *   serialization error). No other row is read, so no lock is needed (CLAUDE.md lesson does not apply).
 * - ai_jobs: a finished job (succeeded, failed, unavailable, switched_off) has finished_at (decision 15).
 * Departures beyond the plan (each a named CHECK, each tested): ai_vendors_key_check (lower-case key),
 * ai_vendors_capabilities_check (non-empty subset of the four adapter capabilities of spec/07 section 3),
 * ai_vendors_endpoint_env_key_check (an env-variable NAME, so a pasted secret is refused), ai_jobs_times_check,
 * ai_jobs_subject_check (type and id together), ai_jobs token and audio counts >= 0, transcript_segments start_ms
 * and seq >= 0, ai_drafts_consult_check (a pre-visit brief, SOAP, prescription or care plan draft names its
 * consult), ai_drafts_reviewed_check (an accepted or partly accepted draft has reviewed_at; not the doctor id,
 * which SET NULL may clear), ai_draft_diffs counts >= 0, ai_live_prompts_dismissed_check,
 * ai_chat_sessions_last_message_check and _closed_check (not before the start), ai_chat_messages_refusal_check
 * (refused exactly when a reason is given).
 */
return new class extends Migration
{
    private const string TRIAGE = "('normal','beyond_normal','danger')";

    public function up(): void
    {
        $triage = self::TRIAGE;

        DB::unprepared(<<<SQL
            ALTER TABLE call_sessions
                ADD CONSTRAINT call_sessions_id_consult_unique UNIQUE (id, consult_id);

            CREATE TABLE ai_vendors (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                key text NOT NULL,
                kind text NOT NULL,
                capabilities text[] NOT NULL,
                endpoint_env_key text NOT NULL,
                model text NULL,
                is_active boolean NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT ai_vendors_key_unique UNIQUE (key),
                CONSTRAINT ai_vendors_key_check CHECK (key ~ '^[a-z][a-z0-9_]*$'),
                CONSTRAINT ai_vendors_kind_check CHECK (kind IN ('fake','self_hosted','external')),
                CONSTRAINT ai_vendors_capabilities_check CHECK (
                    cardinality(capabilities) > 0 AND capabilities <@ ARRAY['stt_batch','stt_live','llm','ocr']::text[]),
                CONSTRAINT ai_vendors_endpoint_env_key_check CHECK (endpoint_env_key ~ '^[A-Z][A-Z0-9_]*$')
            );

            CREATE TABLE ai_jobs (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                kind text NOT NULL,
                vendor_id uuid NOT NULL,
                model text NULL,
                consult_id uuid NULL,
                subject_type text NULL,
                subject_id uuid NULL,
                status text NOT NULL,
                started_at timestamptz(6) NULL,
                finished_at timestamptz(6) NULL,
                input_tokens integer NULL,
                output_tokens integer NULL,
                audio_seconds integer NULL,
                error text NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                -- Target of ai_live_prompts (ai_job_id, consult_id).
                CONSTRAINT ai_jobs_id_consult_unique UNIQUE (id, consult_id),
                CONSTRAINT ai_jobs_vendor_id_foreign FOREIGN KEY (vendor_id) REFERENCES ai_vendors (id) ON DELETE RESTRICT,
                CONSTRAINT ai_jobs_consult_id_foreign FOREIGN KEY (consult_id) REFERENCES consults (id) ON DELETE RESTRICT,
                CONSTRAINT ai_jobs_kind_check CHECK (kind IN ('pre_visit_brief','live_transcript','soap_draft','rx_draft',
                    'care_plan_draft','ocr','voice_note_summary','patient_chat_answer','doctor_finder','report_readback','triage')),
                CONSTRAINT ai_jobs_status_check CHECK (status IN ('queued','running','succeeded','failed','unavailable','switched_off')),
                CONSTRAINT ai_jobs_finished_check CHECK (
                    status NOT IN ('succeeded','failed','unavailable','switched_off') OR finished_at IS NOT NULL),
                CONSTRAINT ai_jobs_times_check CHECK (started_at IS NULL OR finished_at IS NULL OR finished_at >= started_at),
                CONSTRAINT ai_jobs_subject_check CHECK ((subject_type IS NULL) = (subject_id IS NULL)),
                CONSTRAINT ai_jobs_input_tokens_check CHECK (input_tokens >= 0),
                CONSTRAINT ai_jobs_output_tokens_check CHECK (output_tokens >= 0),
                CONSTRAINT ai_jobs_audio_seconds_check CHECK (audio_seconds >= 0)
            );
            CREATE INDEX ai_jobs_vendor_id_index ON ai_jobs (vendor_id);
            -- Q: a consult's AI work by kind (also serves the consult_id foreign key).
            CREATE INDEX ai_jobs_consult_kind_index ON ai_jobs (consult_id, kind);
            -- Q: the worker's open jobs.
            CREATE INDEX ai_jobs_open_index ON ai_jobs (status, created_at) WHERE status IN ('queued','running');

            CREATE TABLE transcript_segments (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                consult_id uuid NOT NULL,
                call_session_id uuid NOT NULL,
                call_participant_id uuid NOT NULL,
                speaker_side text NOT NULL,
                seq integer NOT NULL,
                start_ms bigint NOT NULL,
                end_ms bigint NOT NULL,
                text_enc text NOT NULL,
                confidence_bp integer NULL,
                language text NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                -- A retried batch cannot insert the same line twice (RT-52); also serves the participant foreign key.
                CONSTRAINT transcript_segments_participant_seq_unique UNIQUE (call_participant_id, seq),
                CONSTRAINT transcript_segments_consult_id_foreign FOREIGN KEY (consult_id) REFERENCES consults (id) ON DELETE RESTRICT,
                CONSTRAINT transcript_segments_participant_session_foreign FOREIGN KEY (call_participant_id, call_session_id)
                    REFERENCES call_participants (id, call_session_id) ON DELETE RESTRICT,
                CONSTRAINT transcript_segments_session_consult_foreign FOREIGN KEY (call_session_id, consult_id)
                    REFERENCES call_sessions (id, consult_id) ON DELETE RESTRICT,
                CONSTRAINT transcript_segments_speaker_side_check CHECK (speaker_side IN ('patient','doctor','other')),
                CONSTRAINT transcript_segments_seq_check CHECK (seq >= 0),
                CONSTRAINT transcript_segments_start_ms_check CHECK (start_ms >= 0),
                CONSTRAINT transcript_segments_times_check CHECK (end_ms >= start_ms),
                CONSTRAINT transcript_segments_confidence_bp_check CHECK (confidence_bp BETWEEN 0 AND 10000)
            );
            -- Q: transcript view and source-line lookup (also serves the consult_id foreign key).
            CREATE INDEX transcript_segments_consult_start_index ON transcript_segments (consult_id, start_ms);
            -- Serves the (call_session_id, consult_id) composite foreign key.
            CREATE INDEX transcript_segments_call_session_id_index ON transcript_segments (call_session_id);

            CREATE TABLE ai_drafts (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                consult_id uuid NULL,
                person_id uuid NOT NULL,
                kind text NOT NULL,
                ai_job_id uuid NOT NULL,
                status text NOT NULL,
                content_enc text NOT NULL,
                reviewed_by_doctor_id uuid NULL,
                reviewed_at timestamptz(6) NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                -- Target of the lead's consult_notes (ai_draft_id, consult_id) foreign key (001900).
                CONSTRAINT ai_drafts_id_consult_unique UNIQUE (id, consult_id),
                CONSTRAINT ai_drafts_consult_person_foreign FOREIGN KEY (consult_id, person_id)
                    REFERENCES consults (id, person_id) ON DELETE RESTRICT,
                CONSTRAINT ai_drafts_person_id_foreign FOREIGN KEY (person_id) REFERENCES persons (id) ON DELETE RESTRICT,
                CONSTRAINT ai_drafts_ai_job_id_foreign FOREIGN KEY (ai_job_id) REFERENCES ai_jobs (id) ON DELETE RESTRICT,
                CONSTRAINT ai_drafts_reviewed_by_doctor_id_foreign FOREIGN KEY (reviewed_by_doctor_id)
                    REFERENCES doctors (id) ON DELETE SET NULL,
                CONSTRAINT ai_drafts_kind_check CHECK (kind IN
                    ('pre_visit_brief','soap','prescription','care_plan','ocr_extract','voice_note_summary')),
                CONSTRAINT ai_drafts_status_check CHECK (status IN ('ready','accepted','partly_accepted','discarded','unavailable')),
                CONSTRAINT ai_drafts_consult_check CHECK (
                    kind NOT IN ('pre_visit_brief','soap','prescription','care_plan') OR consult_id IS NOT NULL),
                CONSTRAINT ai_drafts_reviewed_check CHECK (status NOT IN ('accepted','partly_accepted') OR reviewed_at IS NOT NULL)
            );
            -- Q: a consult's drafts by kind (also serves the (consult_id, person_id) composite foreign key).
            CREATE INDEX ai_drafts_consult_kind_index ON ai_drafts (consult_id, kind);
            CREATE INDEX ai_drafts_person_id_index ON ai_drafts (person_id);
            CREATE INDEX ai_drafts_ai_job_id_index ON ai_drafts (ai_job_id);
            CREATE INDEX ai_drafts_reviewed_by_doctor_id_index ON ai_drafts (reviewed_by_doctor_id);

            CREATE TABLE ai_draft_items (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                draft_id uuid NOT NULL,
                section text NOT NULL,
                item_key text NOT NULL,
                text_enc text NOT NULL,
                confidence_bp integer NOT NULL,
                source_segment_ids uuid[] NOT NULL DEFAULT '{}',
                decision text NULL,
                sort smallint NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                -- Also serves the draft_id foreign key.
                CONSTRAINT ai_draft_items_draft_item_key_unique UNIQUE (draft_id, item_key),
                CONSTRAINT ai_draft_items_draft_id_foreign FOREIGN KEY (draft_id) REFERENCES ai_drafts (id) ON DELETE CASCADE,
                CONSTRAINT ai_draft_items_confidence_bp_check CHECK (confidence_bp BETWEEN 0 AND 10000),
                CONSTRAINT ai_draft_items_decision_check CHECK (decision IN ('kept','edited','removed'))
            );

            CREATE TABLE ai_draft_diffs (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                draft_id uuid NOT NULL,
                final_type text NOT NULL,
                final_id uuid NOT NULL,
                diff jsonb NOT NULL,
                kept_count integer NOT NULL,
                edited_count integer NOT NULL,
                removed_count integer NOT NULL,
                added_count integer NOT NULL,
                computed_at timestamptz(6) NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                -- Also serves the draft_id foreign key.
                CONSTRAINT ai_draft_diffs_draft_final_unique UNIQUE (draft_id, final_type, final_id),
                CONSTRAINT ai_draft_diffs_draft_id_foreign FOREIGN KEY (draft_id) REFERENCES ai_drafts (id) ON DELETE CASCADE,
                CONSTRAINT ai_draft_diffs_final_type_check CHECK (final_type IN ('prescription_version','consult_note','care_plan')),
                CONSTRAINT ai_draft_diffs_kept_count_check CHECK (kept_count >= 0),
                CONSTRAINT ai_draft_diffs_edited_count_check CHECK (edited_count >= 0),
                CONSTRAINT ai_draft_diffs_removed_count_check CHECK (removed_count >= 0),
                CONSTRAINT ai_draft_diffs_added_count_check CHECK (added_count >= 0)
            );

            CREATE TABLE ai_live_prompts (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                consult_id uuid NOT NULL,
                ai_job_id uuid NOT NULL,
                kind text NOT NULL,
                text_enc text NOT NULL,
                source_segment_ids uuid[] NOT NULL,
                shown_at timestamptz(6) NOT NULL,
                dismissed_at timestamptz(6) NULL,
                used boolean NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT ai_live_prompts_consult_id_foreign FOREIGN KEY (consult_id) REFERENCES consults (id) ON DELETE RESTRICT,
                CONSTRAINT ai_live_prompts_job_consult_foreign FOREIGN KEY (ai_job_id, consult_id)
                    REFERENCES ai_jobs (id, consult_id) ON DELETE RESTRICT,
                CONSTRAINT ai_live_prompts_kind_check CHECK (kind IN ('ask_about','check_danger_sign','missing_info')),
                CONSTRAINT ai_live_prompts_dismissed_check CHECK (dismissed_at IS NULL OR dismissed_at >= shown_at)
            );
            -- Q: the prompts of a consult in order (also serves the consult_id foreign key).
            CREATE INDEX ai_live_prompts_consult_shown_index ON ai_live_prompts (consult_id, shown_at);
            -- Serves the (ai_job_id, consult_id) composite foreign key.
            CREATE INDEX ai_live_prompts_ai_job_id_index ON ai_live_prompts (ai_job_id);

            CREATE TABLE ai_chat_sessions (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                user_id uuid NOT NULL,
                person_id uuid NOT NULL,
                started_at timestamptz(6) NOT NULL,
                last_message_at timestamptz(6) NOT NULL,
                highest_triage text NOT NULL,
                closed_at timestamptz(6) NULL,
                legal_hold_until timestamptz(6) NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT ai_chat_sessions_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT ai_chat_sessions_person_id_foreign FOREIGN KEY (person_id) REFERENCES persons (id) ON DELETE RESTRICT,
                CONSTRAINT ai_chat_sessions_highest_triage_check CHECK (highest_triage IN {$triage}),
                CONSTRAINT ai_chat_sessions_last_message_check CHECK (last_message_at >= started_at),
                CONSTRAINT ai_chat_sessions_closed_check CHECK (closed_at IS NULL OR closed_at >= started_at)
            );
            -- Q: my helper chats, newest first (also serves the user_id foreign key).
            CREATE INDEX ai_chat_sessions_user_last_message_index ON ai_chat_sessions (user_id, last_message_at DESC);
            CREATE INDEX ai_chat_sessions_person_id_index ON ai_chat_sessions (person_id);

            CREATE OR REPLACE FUNCTION ai_chat_sessions_triage_guard() RETURNS trigger
            LANGUAGE plpgsql AS \$\$
            DECLARE
                ranks constant text[] := ARRAY['normal','beyond_normal','danger'];
            BEGIN
                -- An unknown value has no rank (NULL): ai_chat_sessions_highest_triage_check reports it.
                IF array_position(ranks, NEW.highest_triage) < array_position(ranks, OLD.highest_triage) THEN
                    RAISE EXCEPTION 'ai_chat_sessions: highest_triage only rises (% -> % refused)', OLD.highest_triage, NEW.highest_triage
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            \$\$;
            CREATE TRIGGER ai_chat_sessions_triage_rises BEFORE UPDATE OF highest_triage ON ai_chat_sessions
                FOR EACH ROW EXECUTE FUNCTION ai_chat_sessions_triage_guard();

            CREATE TABLE ai_chat_messages (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                session_id uuid NOT NULL,
                role text NOT NULL,
                capability text NULL,
                body_enc text NOT NULL,
                triage_class text NULL,
                refused boolean NOT NULL DEFAULT false,
                refusal_reason text NULL,
                ai_job_id uuid NULL,
                danger_check_id uuid NULL,
                doctor_chat_id uuid NULL,
                sent_at timestamptz(6) NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT ai_chat_messages_session_id_foreign FOREIGN KEY (session_id) REFERENCES ai_chat_sessions (id) ON DELETE CASCADE,
                CONSTRAINT ai_chat_messages_ai_job_id_foreign FOREIGN KEY (ai_job_id) REFERENCES ai_jobs (id) ON DELETE RESTRICT,
                CONSTRAINT ai_chat_messages_danger_check_id_foreign FOREIGN KEY (danger_check_id)
                    REFERENCES danger_sign_checks (id) ON DELETE RESTRICT,
                CONSTRAINT ai_chat_messages_role_check CHECK (role IN ('user','assistant','system')),
                CONSTRAINT ai_chat_messages_capability_check CHECK (capability IN
                    ('health_info','doctor_finder','report_readback','medicine_explain')),
                CONSTRAINT ai_chat_messages_triage_class_check CHECK (triage_class IN {$triage}),
                CONSTRAINT ai_chat_messages_refusal_reason_check CHECK (refusal_reason IN
                    ('switch_off','dose_change','diagnosis_request','out_of_scope')),
                CONSTRAINT ai_chat_messages_refusal_check CHECK (refused = (refusal_reason IS NOT NULL))
            );
            -- Q: a session's messages in order (also serves the session_id foreign key).
            CREATE INDEX ai_chat_messages_session_sent_index ON ai_chat_messages (session_id, sent_at);
            CREATE INDEX ai_chat_messages_ai_job_id_index ON ai_chat_messages (ai_job_id);
            CREATE INDEX ai_chat_messages_danger_check_id_index ON ai_chat_messages (danger_check_id);
            -- doctor_chats is group portal's table: the lead adds the (doctor_chat_id, session_id) FK in 001900.
            CREATE INDEX ai_chat_messages_doctor_chat_id_index ON ai_chat_messages (doctor_chat_id);
            CREATE TRIGGER ai_chat_messages_append_only BEFORE UPDATE OR DELETE ON ai_chat_messages
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            CREATE TRIGGER ai_chat_messages_no_truncate BEFORE TRUNCATE ON ai_chat_messages
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();
            SQL);
    }

    public function down(): void
    {
        // Dropping a table drops its triggers; core_refuse_change() is shared and stays.
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS ai_chat_messages;
            DROP TABLE IF EXISTS ai_chat_sessions;
            DROP FUNCTION IF EXISTS ai_chat_sessions_triage_guard();
            DROP TABLE IF EXISTS ai_live_prompts;
            DROP TABLE IF EXISTS ai_draft_diffs;
            DROP TABLE IF EXISTS ai_draft_items;
            DROP TABLE IF EXISTS ai_drafts;
            DROP TABLE IF EXISTS transcript_segments;
            DROP TABLE IF EXISTS ai_jobs;
            DROP TABLE IF EXISTS ai_vendors;
            ALTER TABLE call_sessions DROP CONSTRAINT IF EXISTS call_sessions_id_consult_unique;
            SQL);
    }
};
