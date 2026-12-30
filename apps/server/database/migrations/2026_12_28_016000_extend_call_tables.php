<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M05 the running call (plan-WP-16 "Database first", decisions 2 to 18), WP-16a.
 *
 * - call_sessions: one try to call. One open try per consult. The gate (nobody hears anybody before it opens) with its reason,
 *   the last good look, the seconds both were together, and the one open question "did the patient get enough?" with its clock.
 *   An answer stands for ever; only `to_office` is replaced, once, by a person of the office. `node` says on which call server the
 *   room lies, so the new start of one server says nothing about the people on another.
 * - call_participants: one place per person and try; who is connected now, who wanted to come in and could not, who was taken out.
 * - call_rings: the proof that the doctor called. One ring at a time.
 * - call_look_gaps: times in which nobody looked (`silent`) or nobody could come in (`door_shut`): then nobody is judged absent.
 * - call_look_state: one row per call server, the good look before this one.
 * - call_drops: one open break per side. call_invites: wrong tries and the terms that were ticked.
 * - consults: "not enough" needs a sentence. consent_records: the doctor who heard a spoken yes.
 */
return new class extends Migration
{
    private const string OLD_ENDS = "'normal','patient_dropped','doctor_dropped','network','timeout','service_down'";

    private const string NEW_ENDS = "'consent_refused','consent_withdrawn','time_limit','before_gate'";

    public function up(): void
    {
        $this->stopOn('SELECT min(id::text) AS id FROM call_sessions WHERE ended_at IS NULL GROUP BY consult_id HAVING count(*) > 1 ORDER BY 1',
            'a consult has two open calls');
        $this->stopOn('SELECT min(id::text) AS id FROM call_participants WHERE user_id IS NOT NULL GROUP BY call_session_id, user_id HAVING count(*) > 1 ORDER BY 1',
            'a person stands twice in one call');
        $this->stopOn("SELECT id FROM consent_records WHERE method = 'doctor_verbal' ORDER BY id", 'a spoken consent does not say who heard it');
        $this->stopOn("SELECT id FROM consults WHERE service_outcome = 'not_enough' AND service_outcome_note IS NULL ORDER BY id",
            '"not enough" has no sentence');
        $this->stopOn('SELECT id FROM call_invites WHERE accepted_at IS NOT NULL ORDER BY id', 'an invitation was accepted without its terms');

        $ends = self::OLD_ENDS.','.self::NEW_ENDS;
        DB::unprepared(<<<SQL
            ALTER TABLE call_sessions
                ADD COLUMN node text NOT NULL DEFAULT 'main',
                ADD COLUMN opened_by_role text NULL,
                ADD COLUMN gate_opened_at timestamptz(6) NULL,
                ADD COLUMN gate_reason text NULL,
                ADD COLUMN last_seen_at timestamptz(6) NULL,
                ADD COLUMN closed_at timestamptz(6) NULL,
                ADD COLUMN together_seconds integer NOT NULL DEFAULT 0,
                ADD COLUMN decide_until timestamptz(6) NULL,
                ADD COLUMN decided_at timestamptz(6) NULL,
                ADD COLUMN decision text NULL,
                ADD COLUMN decided_by uuid NULL CONSTRAINT call_sessions_decided_by_foreign REFERENCES users (id) ON DELETE RESTRICT,
                ADD COLUMN decided_by_system boolean NOT NULL DEFAULT false,
                ADD COLUMN doctor_statement text NULL,
                ADD COLUMN doctor_statement_note text NULL,
                ADD COLUMN doctor_statement_at timestamptz(6) NULL,
                DROP CONSTRAINT call_sessions_end_reason_check,
                ADD CONSTRAINT call_sessions_end_reason_check CHECK (end_reason IN ({$ends})),
                ADD CONSTRAINT call_sessions_node_check CHECK (node <> ''),
                ADD CONSTRAINT call_sessions_opened_by_role_check CHECK (opened_by_role IN
                    ('patient','guardian','caregiver','family_adult','invitee','health_worker','doctor')),
                ADD CONSTRAINT call_sessions_gate_reason_check CHECK (gate_reason IN ('recording','mode_off','without_recorder','practice')),
                ADD CONSTRAINT call_sessions_gate_check CHECK ((gate_opened_at IS NULL) = (gate_reason IS NULL)),
                ADD CONSTRAINT call_sessions_closed_check CHECK (closed_at IS NULL OR ended_at IS NOT NULL),
                ADD CONSTRAINT call_sessions_together_seconds_check CHECK (together_seconds >= 0),
                ADD CONSTRAINT call_sessions_decision_check CHECK (decision IN ('enough','not_enough','called_again','cancelled','to_office')),
                -- Counted, not compared, so a NULL never slips through: a time, a word and exactly one who decided, or none of them.
                ADD CONSTRAINT call_sessions_decided_check CHECK (
                    num_nonnulls(decided_at, decision) IN (0, 2)
                    AND (decided_by IS NOT NULL)::int + decided_by_system::int = (decided_at IS NOT NULL)::int),
                ADD CONSTRAINT call_sessions_doctor_statement_check CHECK (doctor_statement IN ('enough','not_enough')),
                ADD CONSTRAINT call_sessions_stated_check CHECK (
                    (doctor_statement IS NULL) = (doctor_statement_at IS NULL)
                    AND (doctor_statement_note IS NULL OR doctor_statement IS NOT NULL)
                    AND (doctor_statement IS DISTINCT FROM 'not_enough' OR doctor_statement_note IS NOT NULL));
            -- One open try per consult. Q: the rooms to look at (every 15 seconds).
            CREATE UNIQUE INDEX call_sessions_one_open_unique ON call_sessions (consult_id) WHERE ended_at IS NULL;
            -- Q: rooms that ended here and are not deleted at the call server yet.
            CREATE INDEX call_sessions_unclosed_index ON call_sessions (ended_at) WHERE ended_at IS NOT NULL AND closed_at IS NULL;
            -- Q: open questions whose clock has run out.
            CREATE INDEX call_sessions_decide_index ON call_sessions (decide_until) WHERE decide_until IS NOT NULL AND decided_at IS NULL;
            CREATE INDEX call_sessions_decided_by_index ON call_sessions (decided_by);
            SQL);

        DB::unprepared(<<<'SQL'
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
            CREATE TRIGGER call_sessions_guard BEFORE UPDATE ON call_sessions FOR EACH ROW EXECUTE FUNCTION call_sessions_guard();

            ALTER TABLE call_participants
                ADD COLUMN connected boolean NOT NULL DEFAULT false,
                ADD COLUMN token_at timestamptz(6) NULL,
                ADD COLUMN tried_at timestamptz(6) NULL,
                ADD COLUMN tried_reason text NULL,
                ADD COLUMN seen_at timestamptz(6) NULL,
                ADD COLUMN removed_at timestamptz(6) NULL,
                ADD COLUMN removed_reason text NULL,
                ADD COLUMN video_seconds integer NOT NULL DEFAULT 0,
                ADD COLUMN device_session_id uuid NULL
                    CONSTRAINT call_participants_device_session_id_foreign REFERENCES device_sessions (id) ON DELETE SET NULL,
                ADD CONSTRAINT call_participants_tried_reason_check CHECK (tried_reason IN
                    ('no_microphone','no_camera','no_network','no_browser','no_service','other')),
                ADD CONSTRAINT call_participants_tried_check CHECK ((tried_at IS NULL) = (tried_reason IS NULL)),
                ADD CONSTRAINT call_participants_removed_reason_check CHECK (removed_reason IN ('left','right_lost','call_over','other_doctor')),
                ADD CONSTRAINT call_participants_removed_check CHECK (
                    (removed_at IS NULL) = (removed_reason IS NULL) AND (removed_at IS NULL OR NOT connected)),
                ADD CONSTRAINT call_participants_video_seconds_check CHECK (video_seconds >= 0);
            CREATE UNIQUE INDEX call_participants_one_place_unique ON call_participants (call_session_id, user_id) WHERE user_id IS NOT NULL;
            CREATE INDEX call_participants_device_session_id_index ON call_participants (device_session_id);

            CREATE TABLE call_rings (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                call_session_id uuid NOT NULL CONSTRAINT call_rings_call_session_id_foreign REFERENCES call_sessions (id) ON DELETE CASCADE,
                rung_by uuid NOT NULL CONSTRAINT call_rings_rung_by_foreign REFERENCES users (id) ON DELETE RESTRICT,
                rung_at timestamptz(6) NOT NULL,
                sms_at timestamptz(6) NULL,
                answered_at timestamptz(6) NULL,
                declined_at timestamptz(6) NULL,
                ended_at timestamptz(6) NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                -- An answered or a declined ring is over; a ring nobody took only has its end.
                CONSTRAINT call_rings_answer_check CHECK (num_nonnulls(answered_at, declined_at) <= 1),
                CONSTRAINT call_rings_ended_check CHECK (num_nonnulls(answered_at, declined_at) = 0 OR ended_at IS NOT NULL)
            );
            -- One ring at a time. Q: the rings to end.
            CREATE UNIQUE INDEX call_rings_one_open_unique ON call_rings (call_session_id) WHERE ended_at IS NULL;
            CREATE INDEX call_rings_call_session_id_index ON call_rings (call_session_id, rung_at);
            CREATE INDEX call_rings_rung_by_index ON call_rings (rung_by);

            CREATE TABLE call_look_gaps (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                -- NULL: no room was open, or it holds for all of them.
                call_session_id uuid NULL CONSTRAINT call_look_gaps_call_session_id_foreign REFERENCES call_sessions (id) ON DELETE CASCADE,
                reason text NOT NULL,
                started_at timestamptz(6) NOT NULL,
                ended_at timestamptz(6) NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT call_look_gaps_reason_check CHECK (reason IN ('silent','door_shut')),
                CONSTRAINT call_look_gaps_open_check CHECK (ended_at IS NOT NULL OR (reason = 'door_shut' AND call_session_id IS NULL)),
                CONSTRAINT call_look_gaps_order_check CHECK (ended_at IS NULL OR ended_at >= started_at)
            );
            -- Q: a hole inside a judged window (also serves the call_session_id foreign key).
            CREATE INDEX call_look_gaps_session_started_index ON call_look_gaps (call_session_id, started_at);
            -- The door is shut once at a time.
            CREATE UNIQUE INDEX call_look_gaps_one_open_unique ON call_look_gaps (reason) WHERE ended_at IS NULL;

            CREATE TABLE call_look_state (
                node text NOT NULL PRIMARY KEY,
                last_good_at timestamptz(6) NULL,
                livekit_started_at timestamptz(6) NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT call_look_state_node_check CHECK (node <> '')
            );

            CREATE UNIQUE INDEX call_drops_one_open_unique ON call_drops (call_session_id, party) WHERE reconnected_at IS NULL AND outcome IS NULL;

            ALTER TABLE call_invites
                ADD COLUMN wrong_tries smallint NOT NULL DEFAULT 0,
                ADD COLUMN terms_version integer NULL,
                -- A number may have no account yet, and the page never says so: the row stands all the same (as account_invitations).
                ALTER COLUMN invited_user_id DROP NOT NULL,
                ADD COLUMN phone_hash bytea NULL,
                ADD COLUMN phone_last3 text NULL,
                ADD CONSTRAINT call_invites_phone_hash_check CHECK (octet_length(phone_hash) = 32),
                ADD CONSTRAINT call_invites_phone_last3_check CHECK (phone_last3 ~ '^[0-9]{3}$'),
                ADD CONSTRAINT call_invites_whom_check CHECK (invited_user_id IS NOT NULL OR (phone_hash IS NOT NULL AND accepted_at IS NULL)),
                ADD CONSTRAINT call_invites_wrong_tries_check CHECK (wrong_tries BETWEEN 0 AND 5),
                ADD CONSTRAINT call_invites_terms_check CHECK (accepted_at IS NULL OR terms_version IS NOT NULL);
            -- One live invitation per number and consult.
            CREATE UNIQUE INDEX call_invites_one_number_unique ON call_invites (consult_id, phone_hash) WHERE revoked_at IS NULL;
            -- Q: the open invitations of the number that types a code.
            CREATE INDEX call_invites_phone_open_index ON call_invites (phone_hash) WHERE accepted_at IS NULL AND revoked_at IS NULL;

            ALTER TABLE consults
                -- Since when another doctor has the patient than the first one; NULL: nobody took over.
                ADD COLUMN doctor_changed_at timestamptz(6) NULL,
                ADD CONSTRAINT consults_service_outcome_note_check CHECK (service_outcome IS DISTINCT FROM 'not_enough' OR service_outcome_note IS NOT NULL);
            -- Q: consults that wait for the office, a closed one too (Consult::scopeWaitsForAnswer).
            CREATE INDEX consults_no_outcome_index ON consults (ended_at) WHERE ended_at IS NOT NULL AND service_outcome IS NULL;

            ALTER TABLE consent_records
                ADD COLUMN heard_by_doctor_id uuid NULL CONSTRAINT consent_records_heard_by_doctor_id_foreign REFERENCES doctors (id) ON DELETE RESTRICT,
                ADD CONSTRAINT consent_records_heard_by_check CHECK ((method = 'doctor_verbal') = (heard_by_doctor_id IS NOT NULL));
            CREATE INDEX consent_records_heard_by_doctor_id_index ON consent_records (heard_by_doctor_id);
            SQL);
    }

    public function down(): void
    {
        $old = self::OLD_ENDS;
        $new = self::NEW_ENDS;
        DB::unprepared(<<<SQL
            DROP INDEX consent_records_heard_by_doctor_id_index;
            ALTER TABLE consent_records DROP CONSTRAINT consent_records_heard_by_check, DROP COLUMN heard_by_doctor_id;
            DROP INDEX consults_no_outcome_index;
            ALTER TABLE consults DROP CONSTRAINT consults_service_outcome_note_check, DROP COLUMN doctor_changed_at;
            DROP INDEX call_invites_one_number_unique, call_invites_phone_open_index;
            -- The old table knows no invitation without an account; nobody came in with one of these.
            DELETE FROM call_invites WHERE invited_user_id IS NULL;
            ALTER TABLE call_invites
                ALTER COLUMN invited_user_id SET NOT NULL,
                DROP CONSTRAINT call_invites_whom_check, DROP COLUMN phone_last3, DROP COLUMN phone_hash,
                DROP CONSTRAINT call_invites_terms_check, DROP CONSTRAINT call_invites_wrong_tries_check,
                DROP COLUMN terms_version, DROP COLUMN wrong_tries;
            DROP INDEX call_drops_one_open_unique;
            DROP TABLE call_look_state;
            DROP TABLE call_look_gaps;
            DROP TABLE call_rings;
            DROP INDEX call_participants_one_place_unique, call_participants_device_session_id_index;
            -- The CHECKs of the new columns go with them.
            ALTER TABLE call_participants
                DROP CONSTRAINT call_participants_tried_check, DROP CONSTRAINT call_participants_removed_check,
                DROP COLUMN connected, DROP COLUMN token_at, DROP COLUMN tried_at, DROP COLUMN tried_reason, DROP COLUMN seen_at,
                DROP COLUMN removed_at, DROP COLUMN removed_reason, DROP COLUMN video_seconds, DROP COLUMN device_session_id;
            DROP TRIGGER call_sessions_guard ON call_sessions;
            DROP FUNCTION call_sessions_guard();
            DROP INDEX call_sessions_one_open_unique, call_sessions_unclosed_index, call_sessions_decide_index, call_sessions_decided_by_index;
            -- The old list has no word for the four new ends; `normal` is the one that says least.
            UPDATE call_sessions SET end_reason = 'normal' WHERE end_reason IN ({$new});
            ALTER TABLE call_sessions
                DROP CONSTRAINT call_sessions_end_reason_check,
                ADD CONSTRAINT call_sessions_end_reason_check CHECK (end_reason IN ({$old})),
                DROP CONSTRAINT call_sessions_gate_check, DROP CONSTRAINT call_sessions_closed_check,
                DROP CONSTRAINT call_sessions_decided_check, DROP CONSTRAINT call_sessions_stated_check,
                DROP COLUMN node, DROP COLUMN opened_by_role, DROP COLUMN gate_opened_at, DROP COLUMN gate_reason, DROP COLUMN last_seen_at,
                DROP COLUMN closed_at, DROP COLUMN together_seconds, DROP COLUMN decide_until, DROP COLUMN decided_at, DROP COLUMN decision,
                DROP COLUMN decided_by, DROP COLUMN decided_by_system, DROP COLUMN doctor_statement, DROP COLUMN doctor_statement_note,
                DROP COLUMN doctor_statement_at;
            SQL);
    }

    /** Stops the migration, naming the rows it cannot bring into the rule: it never guesses a value. */
    private function stopOn(string $sql, string $why): void
    {
        $ids = array_column(DB::select($sql), 'id');
        if ($ids !== []) {
            throw new RuntimeException(sprintf('2026_12_28_016000 stops: %s. %d row(s): %s. On a local database run migrate:fresh.', $why, count($ids), implode(', ', $ids)));
        }
    }
};
