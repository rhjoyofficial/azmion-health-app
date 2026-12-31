<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M05 the recording (plan-WP-16 "Database first", decisions 21 to 37), WP-16b.
 *
 * - recordings: how much is missing (`gap_ms`), why there is none (`not_recorded`), from where on it is kept when only the spoken
 *   consent is (`keep_from_ms`), and since when a machine has listened to it.
 * - recording_tracks: one row is ONE PIECE of the sound or the picture of one person, from the wish (`asked`, before the recorder
 *   is called) to the sealed file. A state goes forward only. `offset_ms` is its place on the clock of the recording.
 * - recording_replays: one copy for watching serves everybody who may watch. Who watched and why stands in the access log.
 * - recording_replay_files: one film per person.
 * - recording_requests: one open request per recording; what a patient writes is sealed.
 * - call_sessions: the wait for the recorder and the clock of a consent by voice.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->stopOn('SELECT min(id::text) AS id FROM recording_tracks GROUP BY call_participant_id, kind HAVING count(*) > 1 ORDER BY 1',
            'two pieces of one person have no number');
        $this->stopOn("SELECT id FROM recording_tracks WHERE status = 'complete' ORDER BY id", 'a finished piece was never sealed');
        $this->stopOn('SELECT id FROM recording_replays ORDER BY id', 'a copy of the old kind exists');
        $this->stopOn("SELECT min(id::text) AS id FROM recording_requests WHERE status IN ('requested','approved','delivered') GROUP BY recording_id HAVING count(*) > 1 ORDER BY 1",
            'a recording has two open requests');
        $this->stopOn('SELECT id FROM recording_requests ORDER BY id', 'the words of a request are not sealed');

        DB::unprepared(<<<'SQL'
            ALTER TABLE recordings
                ADD COLUMN gap_ms bigint NOT NULL DEFAULT 0,
                ADD COLUMN keep_from_ms bigint NULL,
                ADD COLUMN not_recorded_reason text NULL,
                ADD COLUMN transcript_opened_at timestamptz(6) NULL,
                DROP CONSTRAINT recordings_status_check,
                ADD CONSTRAINT recordings_status_check CHECK (status IN ('recording','processing','ready','partial','failed','not_recorded','deleted')),
                ADD CONSTRAINT recordings_gap_ms_check CHECK (gap_ms >= 0),
                ADD CONSTRAINT recordings_keep_from_ms_check CHECK (keep_from_ms IS NULL OR (keep_from_ms >= 0 AND mode = 'audio_only')),
                ADD CONSTRAINT recordings_not_recorded_reason_check CHECK (not_recorded_reason IN
                    ('recorder_away','recorder_full','disk_full','no_answer')),
                -- Kept when such a row is deleted at the end of its time, so the reason may stand beside `deleted` too.
                ADD CONSTRAINT recordings_not_recorded_check CHECK (
                    CASE status WHEN 'not_recorded' THEN not_recorded_reason IS NOT NULL WHEN 'deleted' THEN true ELSE not_recorded_reason IS NULL END);
            -- Q: pictures whose time is over, before the sound.
            CREATE INDEX recordings_video_retention_index ON recordings (video_retention_until)
                WHERE deleted_at IS NULL AND video_retention_until IS NOT NULL;
            -- Q: recordings that are not settled yet, every minute.
            CREATE INDEX recordings_unsettled_index ON recordings (created_at) WHERE status IN ('recording','processing');

            ALTER TABLE recording_tracks
                ADD COLUMN piece_no smallint NOT NULL DEFAULT 1,
                ADD COLUMN track_sid text NULL,
                ADD COLUMN started_at timestamptz(6) NULL,
                ADD COLUMN ended_at timestamptz(6) NULL,
                ADD COLUMN next_piece_at timestamptz(6) NULL,
                ADD COLUMN offset_ms bigint NULL,
                ADD COLUMN sha256 bytea NULL,
                ADD COLUMN sealed_at timestamptz(6) NULL,
                ADD COLUMN clear_deleted_at timestamptz(6) NULL,
                ADD COLUMN intake_key text NULL,
                ADD COLUMN failed_reason text NULL,
                ADD COLUMN refused_files jsonb NOT NULL DEFAULT '{}',
                ALTER COLUMN egress_id DROP NOT NULL,
                DROP CONSTRAINT recording_tracks_status_check,
                ADD CONSTRAINT recording_tracks_status_check CHECK (status IN ('asked','active','sealing','complete','failed','deleted')),
                ADD CONSTRAINT recording_tracks_piece_unique UNIQUE (call_participant_id, kind, piece_no),
                ADD CONSTRAINT recording_tracks_piece_no_check CHECK (piece_no >= 1),
                ADD CONSTRAINT recording_tracks_offset_ms_check CHECK (offset_ms >= 0),
                ADD CONSTRAINT recording_tracks_refused_files_check CHECK (jsonb_typeof(refused_files) = 'object'),
                ADD CONSTRAINT recording_tracks_sha256_check CHECK (octet_length(sha256) = 32),
                -- A piece the recorder answered for has its id; a wish that was never answered may end without one.
                ADD CONSTRAINT recording_tracks_egress_check CHECK (egress_id IS NOT NULL OR status IN ('asked','failed','deleted')),
                ADD CONSTRAINT recording_tracks_ended_check CHECK (ended_at IS NULL OR ended_at >= started_at),
                ADD CONSTRAINT recording_tracks_complete_check CHECK (status <> 'complete'
                    OR num_nonnulls(file_id, sha256, sealed_at, started_at, offset_ms, duration_ms, size_bytes) = 7),
                ADD CONSTRAINT recording_tracks_failed_check CHECK (
                    CASE status WHEN 'failed' THEN failed_reason IS NOT NULL WHEN 'deleted' THEN true ELSE failed_reason IS NULL END),
                ADD CONSTRAINT recording_tracks_deleted_check CHECK (status <> 'deleted' OR clear_deleted_at IS NOT NULL);
            ALTER TABLE recording_tracks ALTER COLUMN piece_no DROP DEFAULT;
            -- Q: what is not sealed and cleared away yet; nothing in clear is forgotten.
            CREATE INDEX recording_tracks_unclean_index ON recording_tracks (created_at) WHERE clear_deleted_at IS NULL;

            CREATE OR REPLACE FUNCTION recording_tracks_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    -- A call that began without the recorder goes on trying, so `not_recorded` takes pieces too.
                    PERFORM 1 FROM recordings WHERE id = NEW.recording_id AND status = 'deleted';
                    IF FOUND THEN
                        RAISE EXCEPTION 'recording %: it takes no pieces', NEW.recording_id USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                IF (NEW.recording_id, NEW.call_session_id, NEW.call_participant_id, NEW.kind, NEW.piece_no)
                       IS DISTINCT FROM (OLD.recording_id, OLD.call_session_id, OLD.call_participant_id, OLD.kind, OLD.piece_no)
                   OR (OLD.egress_id IS NOT NULL AND NEW.egress_id IS DISTINCT FROM OLD.egress_id) THEN
                    RAISE EXCEPTION 'piece %: whose it is, its number and its recorder job never change', OLD.id USING ERRCODE = 'restrict_violation';
                END IF;
                -- Only a larger file of the same piece takes the place of the sealed one: the first may have been cut.
                IF OLD.sealed_at IS NOT NULL AND NOT (NEW.file_id <> OLD.file_id AND NEW.size_bytes > OLD.size_bytes AND NEW.status = OLD.status) AND (NEW.sha256, NEW.sealed_at, NEW.duration_ms, NEW.size_bytes)
                       IS DISTINCT FROM (OLD.sha256, OLD.sealed_at, OLD.duration_ms, OLD.size_bytes) THEN
                    RAISE EXCEPTION 'piece %: what was sealed stays as it was sealed', OLD.id USING ERRCODE = 'restrict_violation';
                END IF;
                -- A file may still come for a piece that was called failed (the backup folder of the recorder), so failed goes to sealing.
                IF NEW.status <> OLD.status AND NOT (CASE OLD.status
                        WHEN 'asked' THEN NEW.status IN ('active','sealing','failed','deleted')
                        WHEN 'active' THEN NEW.status IN ('sealing','failed','deleted')
                        WHEN 'sealing' THEN NEW.status IN ('complete','failed','deleted')
                        WHEN 'failed' THEN NEW.status IN ('sealing','deleted')
                        WHEN 'complete' THEN NEW.status = 'deleted'
                        ELSE false END) THEN
                    RAISE EXCEPTION 'piece % may not move from % to %', OLD.id, OLD.status, NEW.status USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER recording_tracks_guard BEFORE INSERT OR UPDATE ON recording_tracks FOR EACH ROW EXECUTE FUNCTION recording_tracks_guard();

            ALTER TABLE recording_replays
                DROP CONSTRAINT recording_replays_purpose_check,
                DROP CONSTRAINT recording_replays_ready_check,
                DROP COLUMN purpose,
                DROP COLUMN hls_prefix,
                ADD COLUMN kind text NOT NULL,
                ADD COLUMN tries smallint NOT NULL DEFAULT 0,
                ADD COLUMN ready_at timestamptz(6) NULL,
                ADD CONSTRAINT recording_replays_kind_check CHECK (kind IN ('full','sound')),
                ADD CONSTRAINT recording_replays_tries_check CHECK (tries BETWEEN 0 AND 2),
                ADD CONSTRAINT recording_replays_ready_check CHECK (status <> 'ready' OR ready_at IS NOT NULL);
            -- One copy of a kind serves everybody; a second person who asks finds the first.
            CREATE UNIQUE INDEX recording_replays_one_alive_unique ON recording_replays (recording_id, kind) WHERE status IN ('queued','composing','ready');

            CREATE TABLE recording_replay_files (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                replay_id uuid NOT NULL,
                call_participant_id uuid NOT NULL,
                file_id uuid NOT NULL,
                offset_ms bigint NOT NULL,
                duration_ms bigint NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT recording_replay_files_replay_id_foreign FOREIGN KEY (replay_id) REFERENCES recording_replays (id) ON DELETE CASCADE,
                CONSTRAINT recording_replay_files_call_participant_id_foreign FOREIGN KEY (call_participant_id)
                    REFERENCES call_participants (id) ON DELETE RESTRICT,
                CONSTRAINT recording_replay_files_file_id_foreign FOREIGN KEY (file_id) REFERENCES files (id) ON DELETE RESTRICT,
                -- Also serves the replay_id foreign key.
                CONSTRAINT recording_replay_files_one_unique UNIQUE (replay_id, call_participant_id),
                CONSTRAINT recording_replay_files_file_id_unique UNIQUE (file_id),
                CONSTRAINT recording_replay_files_offset_ms_check CHECK (offset_ms >= 0),
                CONSTRAINT recording_replay_files_duration_ms_check CHECK (duration_ms > 0)
            );
            CREATE INDEX recording_replay_files_participant_index ON recording_replay_files (call_participant_id);

            -- Q: copies nobody plays any more, whatever became of them.
            DROP INDEX recording_replays_expiry_index;
            CREATE INDEX recording_replays_expiry_index ON recording_replays (expires_at) WHERE status <> 'expired';
            -- Q: viewings without an end, every minute.
            CREATE INDEX recording_access_logs_open_index ON recording_access_logs (started_at) WHERE ended_at IS NULL;

            ALTER TABLE recording_requests RENAME COLUMN reason TO reason_enc;
            -- Empty when a deletion has taken the words (ForgetWishes).
            ALTER TABLE recording_requests ALTER COLUMN reason_enc DROP NOT NULL;
            -- Three people: who asks, who approves, who delivers.
            ALTER TABLE recording_requests
                ADD COLUMN delivered_by uuid NULL,
                ADD CONSTRAINT recording_requests_delivered_by_foreign FOREIGN KEY (delivered_by) REFERENCES users (id) ON DELETE RESTRICT,
                ADD CONSTRAINT recording_requests_deliverer_check CHECK (num_nonnulls(delivered_at, delivered_by) <> 1
                    AND (delivered_by IS NULL OR (delivered_by <> approved_by AND delivered_by <> requested_by)));
            CREATE INDEX recording_requests_delivered_by_index ON recording_requests (delivered_by);
            CREATE UNIQUE INDEX recording_requests_one_open_unique ON recording_requests (recording_id) WHERE status IN ('requested','approved','delivered');

            ALTER TABLE call_sessions
                ADD COLUMN recorder_asked_at timestamptz(6) NULL,
                ADD COLUMN recorder_waived_at timestamptz(6) NULL,
                ADD COLUMN consent_until timestamptz(6) NULL,
                ADD COLUMN consent_agreed_at timestamptz(6) NULL,
                ADD COLUMN consent_confirmed_at timestamptz(6) NULL,
                DROP CONSTRAINT call_sessions_gate_reason_check,
                ADD CONSTRAINT call_sessions_gate_reason_check CHECK (gate_reason IN ('recording','mode_off','without_recorder','practice','consent_talk')),
                ADD CONSTRAINT call_sessions_consent_check CHECK (
                    (gate_reason IS DISTINCT FROM 'consent_talk' OR consent_until IS NOT NULL)
                    AND (consent_agreed_at IS NULL OR consent_until IS NOT NULL)
                    AND (consent_confirmed_at IS NULL OR consent_agreed_at IS NOT NULL)),
                ADD CONSTRAINT call_sessions_recorder_waived_check CHECK (recorder_waived_at IS NULL OR recorder_asked_at IS NOT NULL);
            CREATE OR REPLACE FUNCTION call_sessions_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF (NEW.consult_id, NEW.attempt_no, NEW.livekit_room, NEW.node) IS DISTINCT FROM (OLD.consult_id, OLD.attempt_no, OLD.livekit_room, OLD.node) THEN
                    RAISE EXCEPTION 'call %: its consult, number, room and server never change', OLD.id USING ERRCODE = 'restrict_violation';
                END IF;
                -- The talk about a consent by voice is followed by the consult, once (plan-WP-16 decision 24).
                IF OLD.gate_opened_at IS NOT NULL AND NOT (OLD.gate_reason = 'consent_talk' AND NEW.gate_reason <> 'consent_talk') AND (NEW.gate_opened_at, NEW.gate_reason) IS DISTINCT FROM (OLD.gate_opened_at, OLD.gate_reason) THEN
                    RAISE EXCEPTION 'call %: the gate opens once', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.ended_at IS NOT NULL AND (NEW.ended_at, NEW.end_reason) IS DISTINCT FROM (OLD.ended_at, OLD.end_reason) THEN
                    RAISE EXCEPTION 'call %: an ended call stays as it ended', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.decided_at IS NOT NULL AND (NEW.decided_at, NEW.decision, NEW.decided_by, NEW.decided_by_system)
                       IS DISTINCT FROM (OLD.decided_at, OLD.decision, OLD.decided_by, OLD.decided_by_system)
                   AND NOT (OLD.decision = 'to_office' AND NEW.decision IN ('enough','not_enough') AND NEW.decided_by IS NOT NULL) THEN
                    RAISE EXCEPTION 'call %: the answer stands; only the office replaces to_office, once', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            -- Race C8: whoever begins to need a recording (a complaint, an incident, a request, a review) changes its row, the one the
            -- deletion locks. So one of the two waits for the other at every isolation level, whatever code writes the case. The names
            -- begin small, so they fire after the foreign keys have locked the person and the consult: the order of the deletion.
            CREATE OR REPLACE FUNCTION recordings_needed_by_case() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                it jsonb := to_jsonb(NEW);
            BEGIN
                IF it->>'recording_id' IS NOT NULL THEN
                    UPDATE recordings SET updated_at = updated_at WHERE id = (it->>'recording_id')::uuid AND deleted_at IS NULL;
                END IF;
                IF it->>'consult_id' IS NOT NULL THEN
                    UPDATE recordings SET updated_at = updated_at WHERE consult_id = (it->>'consult_id')::uuid AND deleted_at IS NULL;
                ELSIF it->>'booking_id' IS NOT NULL THEN
                    UPDATE recordings SET updated_at = updated_at
                        WHERE consult_id IN (SELECT id FROM consults WHERE booking_id = (it->>'booking_id')::uuid) AND deleted_at IS NULL;
                END IF;
                RETURN NULL;
            END;
            $$;
            CREATE TRIGGER recording_needed AFTER INSERT OR UPDATE OF status, category, consult_id, booking_id ON complaints
                FOR EACH ROW EXECUTE FUNCTION recordings_needed_by_case();
            CREATE TRIGGER recording_needed AFTER INSERT OR UPDATE OF status, consult_id ON incidents
                FOR EACH ROW EXECUTE FUNCTION recordings_needed_by_case();
            CREATE TRIGGER recording_needed AFTER INSERT OR UPDATE OF status ON recording_requests
                FOR EACH ROW EXECUTE FUNCTION recordings_needed_by_case();
            CREATE TRIGGER recording_needed AFTER INSERT OR UPDATE OF status ON quality_reviews
                FOR EACH ROW EXECUTE FUNCTION recordings_needed_by_case();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER recording_needed ON quality_reviews;
            DROP TRIGGER recording_needed ON recording_requests;
            DROP TRIGGER recording_needed ON incidents;
            DROP TRIGGER recording_needed ON complaints;
            DROP FUNCTION recordings_needed_by_case();

            CREATE OR REPLACE FUNCTION call_sessions_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF (NEW.consult_id, NEW.attempt_no, NEW.livekit_room, NEW.node) IS DISTINCT FROM (OLD.consult_id, OLD.attempt_no, OLD.livekit_room, OLD.node) THEN
                    RAISE EXCEPTION 'call %: its consult, number, room and server never change', OLD.id USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.gate_opened_at IS NOT NULL AND (NEW.gate_opened_at, NEW.gate_reason) IS DISTINCT FROM (OLD.gate_opened_at, OLD.gate_reason) THEN
                    RAISE EXCEPTION 'call %: the gate opens once', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.ended_at IS NOT NULL AND (NEW.ended_at, NEW.end_reason) IS DISTINCT FROM (OLD.ended_at, OLD.end_reason) THEN
                    RAISE EXCEPTION 'call %: an ended call stays as it ended', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.decided_at IS NOT NULL AND (NEW.decided_at, NEW.decision, NEW.decided_by, NEW.decided_by_system)
                       IS DISTINCT FROM (OLD.decided_at, OLD.decision, OLD.decided_by, OLD.decided_by_system)
                   AND NOT (OLD.decision = 'to_office' AND NEW.decision IN ('enough','not_enough') AND NEW.decided_by IS NOT NULL) THEN
                    RAISE EXCEPTION 'call %: the answer stands; only the office replaces to_office, once', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            -- The old list has no word for the talk about the consent; `practice` says least.
            ALTER TABLE call_sessions DISABLE TRIGGER call_sessions_guard;
            UPDATE call_sessions SET gate_reason = 'practice' WHERE gate_reason = 'consent_talk';
            ALTER TABLE call_sessions ENABLE TRIGGER call_sessions_guard;
            ALTER TABLE call_sessions
                DROP CONSTRAINT call_sessions_consent_check, DROP CONSTRAINT call_sessions_recorder_waived_check,
                DROP CONSTRAINT call_sessions_gate_reason_check,
                ADD CONSTRAINT call_sessions_gate_reason_check CHECK (gate_reason IN ('recording','mode_off','without_recorder','practice')),
                DROP COLUMN recorder_asked_at, DROP COLUMN recorder_waived_at, DROP COLUMN consent_until, DROP COLUMN consent_agreed_at,
                DROP COLUMN consent_confirmed_at;

            DROP INDEX recording_requests_one_open_unique;
            ALTER TABLE recording_requests DROP COLUMN delivered_by;
            UPDATE recording_requests SET reason_enc = '' WHERE reason_enc IS NULL;
            ALTER TABLE recording_requests ALTER COLUMN reason_enc SET NOT NULL;
            ALTER TABLE recording_requests RENAME COLUMN reason_enc TO reason;

            DROP TABLE recording_replay_files;
            DROP INDEX recording_access_logs_open_index;
            DROP INDEX recording_replays_expiry_index;
            CREATE INDEX recording_replays_expiry_index ON recording_replays (expires_at) WHERE status = 'ready';
            DROP INDEX recording_replays_one_alive_unique;
            -- A copy is made again when somebody asks; the old table has no place for one of the new kind.
            DELETE FROM recording_replays;
            ALTER TABLE recording_replays
                DROP CONSTRAINT recording_replays_ready_check,
                DROP COLUMN kind, DROP COLUMN tries, DROP COLUMN ready_at,
                ADD COLUMN purpose text NOT NULL,
                ADD COLUMN hls_prefix text NULL,
                ADD CONSTRAINT recording_replays_purpose_check CHECK (purpose IN ('patient_replay','quality_review','request_delivery')),
                ADD CONSTRAINT recording_replays_ready_check CHECK (status <> 'ready' OR hls_prefix IS NOT NULL);

            DROP TRIGGER recording_tracks_guard ON recording_tracks;
            DROP FUNCTION recording_tracks_guard();
            DROP INDEX recording_tracks_unclean_index;
            -- A wish nobody answered has no id of the recorder, and the old table wants one: such a row never held a file.
            DELETE FROM recording_tracks WHERE egress_id IS NULL;
            UPDATE recording_tracks SET status = 'active' WHERE status = 'sealing';
            UPDATE recording_tracks SET status = 'failed' WHERE status = 'deleted';
            ALTER TABLE recording_tracks
                DROP CONSTRAINT recording_tracks_status_check, DROP CONSTRAINT recording_tracks_piece_unique,
                DROP CONSTRAINT recording_tracks_egress_check, DROP CONSTRAINT recording_tracks_ended_check,
                DROP CONSTRAINT recording_tracks_complete_check, DROP CONSTRAINT recording_tracks_failed_check,
                DROP CONSTRAINT recording_tracks_deleted_check,
                ALTER COLUMN egress_id SET NOT NULL,
                DROP COLUMN piece_no, DROP COLUMN track_sid, DROP COLUMN started_at, DROP COLUMN ended_at, DROP COLUMN next_piece_at,
                DROP COLUMN offset_ms, DROP COLUMN sha256, DROP COLUMN sealed_at, DROP COLUMN clear_deleted_at, DROP COLUMN intake_key,
                DROP COLUMN failed_reason, DROP COLUMN refused_files,
                ADD CONSTRAINT recording_tracks_status_check CHECK (status IN ('active','complete','failed'));

            DROP INDEX recordings_video_retention_index;
            DROP INDEX recordings_unsettled_index;
            -- "There is no recording" was no word of the old list: `failed`, nothing usable, is the nearest.
            UPDATE recordings SET status = 'failed', not_recorded_reason = NULL WHERE status = 'not_recorded';
            ALTER TABLE recordings
                DROP CONSTRAINT recordings_status_check, DROP CONSTRAINT recordings_not_recorded_check, DROP CONSTRAINT recordings_keep_from_ms_check,
                DROP COLUMN gap_ms, DROP COLUMN keep_from_ms, DROP COLUMN not_recorded_reason, DROP COLUMN transcript_opened_at,
                ADD CONSTRAINT recordings_status_check CHECK (status IN ('recording','processing','ready','partial','failed','deleted'));
            SQL);
    }

    /** Stops the migration, naming the rows it cannot bring into the rule: it never guesses a value. */
    private function stopOn(string $sql, string $why): void
    {
        $ids = array_column(DB::select($sql), 'id');
        if ($ids !== []) {
            throw new RuntimeException(sprintf('2026_12_30_016010 stops: %s. %d row(s): %s. On a local database run migrate:fresh.', $why, count($ids), implode(', ', $ids)));
        }
    }
};
