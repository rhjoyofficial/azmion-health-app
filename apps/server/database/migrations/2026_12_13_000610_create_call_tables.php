<?php

declare(strict_types=1);

use App\Core\Database\Partitions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M05 calls (spec/02 section 6, FR-CALL-01, 04, 06 to 08, 10): call_sessions, call_participants, call_invites,
 * call_drops, call_quality_stats (PARTITIONED), call_messages (APPEND-ONLY).
 * - call_invites.code_hash is bytea, 32 bytes (plan-WP-04 decision 12: every *_hash is bytea; SHA-256 of the code).
 * - call_quality_stats is PARTITIONED monthly on `minute` (decision 13, config core.partitions), primary key
 *   (id, minute), no DEFAULT partition; this migration makes the months from core.partitions.first_month and the
 *   core:partitions job keeps them ahead. No foreign keys (decision 3 exception, spec/02 names none): one row per
 *   participant per minute is the busiest insert of a call, and the rows leave by dropping a month.
 *   "One row per participant per minute" is a UNIQUE (call_participant_id, minute) (it includes the partition key)
 *   and `minute` must be a whole UTC minute.
 * - call_messages is APPEND-ONLY (core_refuse_change(), UPDATE, DELETE and TRUNCATE refused).
 * - call_drops.support_task_id (M09) and refund_id (M08) point into other WP-04 groups: plain indexed uuids here,
 *   the lead adds their FKs in 2026_12_13_001100.
 * - call_invites.invited_by gets FK users RESTRICT (spec says "FK users", plan decision 3).
 * - Departures beyond spec/02, each a named CHECK: counters >= 0; an AI agent is the only participant without a
 *   login; the code hash is 32 bytes; a drop marked 'reconnected' has reconnected_at; a slot hold follows a doctor
 *   drop only; quality figures >= 0 and packet loss <= 1000 per mille.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE call_sessions (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                consult_id uuid NOT NULL,
                attempt_no smallint NOT NULL,
                livekit_room text NOT NULL,
                started_at timestamptz(6) NULL,
                ended_at timestamptz(6) NULL,
                end_reason text NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT call_sessions_livekit_room_unique UNIQUE (livekit_room),
                -- Also serves the consult_id foreign key.
                CONSTRAINT call_sessions_consult_attempt_unique UNIQUE (consult_id, attempt_no),
                CONSTRAINT call_sessions_consult_id_foreign FOREIGN KEY (consult_id) REFERENCES consults (id) ON DELETE RESTRICT,
                CONSTRAINT call_sessions_attempt_no_check CHECK (attempt_no >= 1),
                CONSTRAINT call_sessions_end_reason_check CHECK (end_reason IN
                    ('normal','patient_dropped','doctor_dropped','network','timeout','service_down'))
            );

            CREATE TABLE call_participants (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                call_session_id uuid NOT NULL,
                user_id uuid NULL,
                role text NOT NULL,
                livekit_identity text NOT NULL,
                joined_at timestamptz(6) NULL,
                left_at timestamptz(6) NULL,
                drop_count smallint NOT NULL DEFAULT 0,
                audio_fallback_seconds integer NOT NULL DEFAULT 0,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                -- Also serves the call_session_id foreign key.
                CONSTRAINT call_participants_session_identity_unique UNIQUE (call_session_id, livekit_identity),
                -- Target of recording_tracks (call_participant_id, call_session_id).
                CONSTRAINT call_participants_id_session_unique UNIQUE (id, call_session_id),
                CONSTRAINT call_participants_call_session_id_foreign FOREIGN KEY (call_session_id)
                    REFERENCES call_sessions (id) ON DELETE CASCADE,
                -- RESTRICT as spec/02 says: SET NULL would turn a person into the AI agent.
                CONSTRAINT call_participants_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT call_participants_role_check CHECK (role IN
                    ('patient','guardian','caregiver','family_adult','invitee','health_worker','doctor','ai_agent')),
                CONSTRAINT call_participants_user_check CHECK (user_id IS NOT NULL OR role = 'ai_agent'),
                CONSTRAINT call_participants_drop_count_check CHECK (drop_count >= 0),
                CONSTRAINT call_participants_audio_fallback_seconds_check CHECK (audio_fallback_seconds >= 0)
            );
            CREATE INDEX call_participants_user_id_index ON call_participants (user_id);

            CREATE TABLE call_invites (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                consult_id uuid NOT NULL,
                invited_user_id uuid NOT NULL,
                invited_by uuid NOT NULL,
                code_hash bytea NOT NULL,
                expires_at timestamptz(6) NOT NULL,
                accepted_at timestamptz(6) NULL,
                revoked_at timestamptz(6) NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT call_invites_consult_id_foreign FOREIGN KEY (consult_id) REFERENCES consults (id) ON DELETE CASCADE,
                CONSTRAINT call_invites_invited_user_id_foreign FOREIGN KEY (invited_user_id) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT call_invites_invited_by_foreign FOREIGN KEY (invited_by) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT call_invites_code_hash_check CHECK (octet_length(code_hash) = 32)
            );
            -- One live invite per person per consult (also serves the consult_id foreign key).
            CREATE UNIQUE INDEX call_invites_one_live_unique ON call_invites (consult_id, invited_user_id) WHERE revoked_at IS NULL;
            -- Full index for the consult_id foreign key: the partial unique above skips revoked invites.
            CREATE INDEX call_invites_consult_id_index ON call_invites (consult_id);
            CREATE INDEX call_invites_invited_user_id_index ON call_invites (invited_user_id);
            CREATE INDEX call_invites_invited_by_index ON call_invites (invited_by);

            CREATE TABLE call_drops (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                call_session_id uuid NOT NULL,
                party text NOT NULL,
                dropped_at timestamptz(6) NOT NULL,
                reconnected_at timestamptz(6) NULL,
                hold_until timestamptz(6) NULL,
                outcome text NULL,
                -- FK support_tasks (M09) and refunds (M08) come in 2026_12_13_001100.
                support_task_id uuid NULL,
                refund_id uuid NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT call_drops_call_session_id_foreign FOREIGN KEY (call_session_id)
                    REFERENCES call_sessions (id) ON DELETE CASCADE,
                CONSTRAINT call_drops_party_check CHECK (party IN ('patient','doctor')),
                CONSTRAINT call_drops_outcome_check CHECK (outcome IN ('reconnected','call_back','refund','closed_enough')),
                CONSTRAINT call_drops_reconnected_check CHECK (outcome <> 'reconnected' OR reconnected_at IS NOT NULL),
                CONSTRAINT call_drops_hold_check CHECK (hold_until IS NULL OR party = 'doctor')
            );
            CREATE INDEX call_drops_call_session_id_index ON call_drops (call_session_id);
            CREATE INDEX call_drops_support_task_id_index ON call_drops (support_task_id);
            CREATE INDEX call_drops_refund_id_index ON call_drops (refund_id);

            CREATE TABLE call_quality_stats (
                id uuid NOT NULL DEFAULT uuidv7(),
                minute timestamptz(6) NOT NULL,
                call_participant_id uuid NOT NULL,
                consult_id uuid NOT NULL,
                bitrate_kbps integer NULL,
                packet_loss_pm smallint NULL,
                rtt_ms integer NULL,
                quality text NULL,
                video_on boolean NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                PRIMARY KEY (id, minute),
                CONSTRAINT call_quality_stats_participant_minute_unique UNIQUE (call_participant_id, minute),
                CONSTRAINT call_quality_stats_minute_check CHECK (
                    date_trunc('minute', minute AT TIME ZONE 'UTC') = minute AT TIME ZONE 'UTC'),
                CONSTRAINT call_quality_stats_bitrate_kbps_check CHECK (bitrate_kbps >= 0),
                CONSTRAINT call_quality_stats_packet_loss_pm_check CHECK (packet_loss_pm BETWEEN 0 AND 1000),
                CONSTRAINT call_quality_stats_rtt_ms_check CHECK (rtt_ms >= 0),
                CONSTRAINT call_quality_stats_quality_check CHECK (quality IN ('excellent','good','poor','lost'))
            ) PARTITION BY RANGE (minute);
            -- Q: a consult's quality over the call (video_seconds sum, FR-CALL-10).
            CREATE INDEX call_quality_stats_consult_minute_index ON call_quality_stats (consult_id, minute);
            -- Rows leave by dropping a whole month, never by emptying the table. Each partition gets the same trigger
            -- from the Partitions tool (statement triggers are not cloned to partitions).
            CREATE TRIGGER call_quality_stats_no_truncate BEFORE TRUNCATE ON call_quality_stats
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            CREATE TABLE call_messages (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                consult_id uuid NOT NULL,
                sender_user_id uuid NOT NULL,
                body_enc text NULL,
                file_id uuid NULL,
                sent_at timestamptz(6) NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT call_messages_consult_id_foreign FOREIGN KEY (consult_id) REFERENCES consults (id) ON DELETE RESTRICT,
                CONSTRAINT call_messages_sender_user_id_foreign FOREIGN KEY (sender_user_id) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT call_messages_file_id_foreign FOREIGN KEY (file_id) REFERENCES files (id) ON DELETE RESTRICT,
                CONSTRAINT call_messages_content_check CHECK (body_enc IS NOT NULL OR file_id IS NOT NULL)
            );
            -- Q: a consult's chat in order (also serves the consult_id foreign key).
            CREATE INDEX call_messages_consult_sent_index ON call_messages (consult_id, sent_at);
            CREATE INDEX call_messages_sender_user_id_index ON call_messages (sender_user_id);
            CREATE INDEX call_messages_file_id_index ON call_messages (file_id);
            CREATE TRIGGER call_messages_append_only BEFORE UPDATE OR DELETE ON call_messages
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            CREATE TRIGGER call_messages_no_truncate BEFORE TRUNCATE ON call_messages
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();
            SQL);

        // Real clock here: core.partitions.first_month through this month plus the months ahead.
        app(Partitions::class)->ensureFromFirstMonth('call_quality_stats');
    }

    public function down(): void
    {
        // Dropping the partitioned parent drops its partitions too.
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS call_messages;
            DROP TABLE IF EXISTS call_quality_stats;
            DROP TABLE IF EXISTS call_drops;
            DROP TABLE IF EXISTS call_invites;
            DROP TABLE IF EXISTS call_participants;
            DROP TABLE IF EXISTS call_sessions;
            SQL);
    }
};
