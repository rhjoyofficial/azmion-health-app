<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M05 recordings (spec/02 section 6, FR-CALL-09, CR-10, DR-23, RT-41): recording_mode_rules, recordings,
 * recording_tracks, recording_access_logs (APPEND-ONLY), recording_replays.
 * - recording_mode_rules.booking_kind takes the bookings.kind list, as spec/02 says ("CHECK IN the bookings.kind
 *   list"); the spec's example list in brackets leaves out 'referral', the CHECK follows the rule, not the example.
 * - recording_access_logs has no FK on recording_id or user_id (plan-WP-04 decision 3: an audit log outlives what it
 *   records, like access_logs). It is APPEND-ONLY with one exception: ended_at may be written once, from NULL to a
 *   time not before started_at, so a viewing is logged when it starts and closed when it ends (otherwise ended_at
 *   could never be filled). Every other UPDATE, every DELETE and TRUNCATE are refused.
 *   The reason CHECK spells out "reason IS NOT NULL": spec/02 wrote char_length(reason) >= 10, which a NULL passes.
 * - A track's participant belongs to the track's session: (call_participant_id, call_session_id) ->
 *   call_participants (id, call_session_id). Not asked by the plan; same composite-FK rule (decision 4).
 * - Departures beyond spec/02, each a named CHECK: a deleted recording has deleted_at and only a deleted one has
 *   it; only an audio_video recording has a video retention date; sizes >= 0; basis_type and basis_id come
 *   together; a ready replay has its hls_prefix.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE recording_mode_rules (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                speciality_id uuid NULL,
                booking_kind text NULL,
                mode text NOT NULL,
                reason text NOT NULL,
                set_by uuid NOT NULL,
                is_active boolean NOT NULL DEFAULT true,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT recording_mode_rules_speciality_id_foreign FOREIGN KEY (speciality_id)
                    REFERENCES specialities (id) ON DELETE RESTRICT,
                CONSTRAINT recording_mode_rules_set_by_foreign FOREIGN KEY (set_by) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT recording_mode_rules_booking_kind_check CHECK (booking_kind IN
                    ('scheduled','instant','follow_up','referral','report_followup','alert_followup')),
                CONSTRAINT recording_mode_rules_mode_check CHECK (mode IN ('off','audio_only','audio_video')),
                CONSTRAINT recording_mode_rules_reason_check CHECK (char_length(reason) >= 5),
                CONSTRAINT recording_mode_rules_target_check CHECK (speciality_id IS NOT NULL OR booking_kind IS NOT NULL)
            );
            -- One active rule per speciality and consult type; NULL counts as a value (a "whole speciality" rule).
            CREATE UNIQUE INDEX recording_mode_rules_one_active_unique ON recording_mode_rules (speciality_id, booking_kind)
                NULLS NOT DISTINCT WHERE is_active;
            -- Q: mode lookup when a consult is created (also serves the speciality_id foreign key).
            CREATE INDEX recording_mode_rules_lookup_index ON recording_mode_rules (speciality_id, booking_kind);
            CREATE INDEX recording_mode_rules_set_by_index ON recording_mode_rules (set_by);

            CREATE TABLE recordings (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                consult_id uuid NOT NULL,
                mode text NOT NULL,
                status text NOT NULL,
                started_at timestamptz(6) NULL,
                ended_at timestamptz(6) NULL,
                patient_replay_until timestamptz(6) NULL,
                retention_until timestamptz(6) NOT NULL,
                video_retention_until timestamptz(6) NULL,
                deleted_at timestamptz(6) NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT recordings_consult_id_unique UNIQUE (consult_id),
                CONSTRAINT recordings_consult_id_foreign FOREIGN KEY (consult_id) REFERENCES consults (id) ON DELETE RESTRICT,
                CONSTRAINT recordings_mode_check CHECK (mode IN ('audio_only','audio_video')),
                CONSTRAINT recordings_status_check CHECK (status IN ('recording','processing','ready','partial','failed','deleted')),
                CONSTRAINT recordings_deleted_check CHECK ((status = 'deleted') = (deleted_at IS NOT NULL)),
                CONSTRAINT recordings_video_retention_check CHECK (video_retention_until IS NULL OR mode = 'audio_video')
            );
            -- Q: retention sweep.
            CREATE INDEX recordings_retention_index ON recordings (retention_until) WHERE deleted_at IS NULL;

            CREATE TABLE recording_tracks (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                recording_id uuid NOT NULL,
                call_session_id uuid NOT NULL,
                call_participant_id uuid NOT NULL,
                kind text NOT NULL,
                egress_id text NOT NULL,
                file_id uuid NULL,
                status text NOT NULL,
                duration_ms bigint NULL,
                size_bytes bigint NULL,
                codec text NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT recording_tracks_egress_id_unique UNIQUE (egress_id),
                CONSTRAINT recording_tracks_recording_id_foreign FOREIGN KEY (recording_id) REFERENCES recordings (id) ON DELETE CASCADE,
                CONSTRAINT recording_tracks_call_session_id_foreign FOREIGN KEY (call_session_id)
                    REFERENCES call_sessions (id) ON DELETE RESTRICT,
                CONSTRAINT recording_tracks_call_participant_id_foreign FOREIGN KEY (call_participant_id)
                    REFERENCES call_participants (id) ON DELETE RESTRICT,
                CONSTRAINT recording_tracks_participant_session_foreign FOREIGN KEY (call_participant_id, call_session_id)
                    REFERENCES call_participants (id, call_session_id) ON DELETE RESTRICT,
                CONSTRAINT recording_tracks_file_id_foreign FOREIGN KEY (file_id) REFERENCES files (id) ON DELETE RESTRICT,
                CONSTRAINT recording_tracks_kind_check CHECK (kind IN ('audio','video')),
                CONSTRAINT recording_tracks_status_check CHECK (status IN ('active','complete','failed')),
                CONSTRAINT recording_tracks_duration_ms_check CHECK (duration_ms >= 0),
                CONSTRAINT recording_tracks_size_bytes_check CHECK (size_bytes >= 0)
            );
            CREATE INDEX recording_tracks_recording_id_index ON recording_tracks (recording_id);
            CREATE INDEX recording_tracks_call_session_id_index ON recording_tracks (call_session_id);
            -- Also serves the (call_participant_id, call_session_id) composite foreign key.
            CREATE INDEX recording_tracks_call_participant_id_index ON recording_tracks (call_participant_id);
            CREATE INDEX recording_tracks_file_id_index ON recording_tracks (file_id);

            CREATE TABLE recording_access_logs (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                recording_id uuid NOT NULL,
                user_id uuid NOT NULL,
                role text NOT NULL,
                purpose text NOT NULL,
                reason text NULL,
                basis_type text NULL,
                basis_id uuid NULL,
                started_at timestamptz(6) NOT NULL,
                ended_at timestamptz(6) NULL,
                ip inet NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT recording_access_logs_purpose_check CHECK (purpose IN
                    ('patient_replay','consult_doctor','medical_lead','quality_review','complaint','incident','request_delivery')),
                CONSTRAINT recording_access_logs_reason_check CHECK (
                    purpose IN ('patient_replay','consult_doctor') OR (reason IS NOT NULL AND char_length(reason) >= 10)),
                CONSTRAINT recording_access_logs_basis_type_check CHECK (basis_type IN
                    ('complaint','incident','quality_sample','recording_request')),
                CONSTRAINT recording_access_logs_basis_pair_check CHECK ((basis_type IS NULL) = (basis_id IS NULL)),
                -- Staff view only on a complaint, incident, quality sample or approved request (RT-41).
                CONSTRAINT recording_access_logs_basis_check CHECK (
                    purpose NOT IN ('quality_review','complaint','incident') OR basis_id IS NOT NULL),
                CONSTRAINT recording_access_logs_ended_check CHECK (ended_at IS NULL OR ended_at >= started_at)
            );
            -- Q: who viewed this recording.
            CREATE INDEX recording_access_logs_recording_started_index ON recording_access_logs (recording_id, started_at DESC);
            -- Q: what this user viewed.
            CREATE INDEX recording_access_logs_user_started_index ON recording_access_logs (user_id, started_at DESC);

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
            CREATE TRIGGER recording_access_logs_append_only BEFORE UPDATE OR DELETE ON recording_access_logs
                FOR EACH ROW EXECUTE FUNCTION recording_access_logs_guard();
            CREATE TRIGGER recording_access_logs_no_truncate BEFORE TRUNCATE ON recording_access_logs
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            CREATE TABLE recording_replays (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                recording_id uuid NOT NULL,
                purpose text NOT NULL,
                status text NOT NULL,
                hls_prefix text NULL,
                expires_at timestamptz(6) NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT recording_replays_recording_id_foreign FOREIGN KEY (recording_id) REFERENCES recordings (id) ON DELETE CASCADE,
                CONSTRAINT recording_replays_purpose_check CHECK (purpose IN ('patient_replay','quality_review','request_delivery')),
                CONSTRAINT recording_replays_status_check CHECK (status IN ('queued','composing','ready','failed','expired')),
                CONSTRAINT recording_replays_ready_check CHECK (status <> 'ready' OR hls_prefix IS NOT NULL)
            );
            CREATE INDEX recording_replays_recording_id_index ON recording_replays (recording_id);
            -- Q: expiry sweep of composed copies.
            CREATE INDEX recording_replays_expiry_index ON recording_replays (expires_at) WHERE status = 'ready';
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS recording_replays;
            DROP TABLE IF EXISTS recording_access_logs;
            DROP FUNCTION IF EXISTS recording_access_logs_guard();
            DROP TABLE IF EXISTS recording_tracks;
            DROP TABLE IF EXISTS recordings;
            DROP TABLE IF EXISTS recording_mode_rules;
            SQL);
    }
};
