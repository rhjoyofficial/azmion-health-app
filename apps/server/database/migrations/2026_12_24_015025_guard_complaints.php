<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/*
 * Complaints (plan-WP-15 "Database first", 015025; decisions 26 to 32 and 40).
 *
 * - What was filed never changes, the steps go one way, and the date moves only with a reopening, which is counted.
 * - Nobody is judge in their own case, complaint_party(): not the one it is about, not the doctor of its consult or booking (also when
 *   no field was filled in), not whoever filed it; each also not with another login on the same number.
 * - The doctor of the visit is written into about_doctor_id by the guard itself, unless this doctor files. A visit that was missing can be
 *   added once, by the medical lead or an admin, and only one of the same person.
 * - Every step and every change of a field that decides who reads it or when it is late has its line in the history: complaint_events.changed
 *   names the fields. Asked at the commit, by the order in which the lines were written (`seq`).
 * - A complaint from the contact page is opened by an admin or the medical lead alone, with the kept words letter for letter (the same
 *   sealed text). There it ends as a real complaint, or as spam by an admin; what the office handed over also by a word of an admin or
 *   the medical lead.
 * - complaint_statements: one question to the doctor, one answer, then frozen. A question tells its reader that there is a complaint, so it
 *   goes only to the doctor the case is about, from somebody who reads the words and is no party, and only until our answer is out.
 */
return new class extends Migration
{
    private const string OLD_TOPICS = "'doctor_conduct','no_show','payment','refund','technical','privacy','prescription','other'";

    public function up(): void
    {
        $this->stopWhen(
            "SELECT string_agg(c.number, ', ') FROM complaints c
              WHERE c.assigned_to IN (SELECT me.id FROM users me JOIN users other ON other.id = me.id OR other.phone_hash = me.phone_hash
                WHERE other.id = c.raised_by OR other.id IN (SELECT d.user_id FROM doctors d
                    WHERE d.id = (SELECT doctor_id FROM consults WHERE id = c.consult_id) OR d.id = (SELECT doctor_id FROM bookings WHERE id = c.booking_id)))",
            'a complaint is handled by somebody it is about, or by its author; give it to somebody else first',
        );
        DB::unprepared('ALTER TABLE complaints DROP CONSTRAINT complaints_category_check,
            ADD CONSTRAINT complaints_category_check CHECK (category IN ('.self::OLD_TOPICS.",'staff_conduct'))");

        DB::unprepared(<<<'SQL'
            CREATE SEQUENCE complaint_number_seq OWNED BY complaints.number;
            ALTER TABLE complaints
                ADD COLUMN about_doctor_id uuid NULL REFERENCES doctors (id) ON DELETE RESTRICT,
                ADD COLUMN about_user_id uuid NULL REFERENCES users (id) ON DELETE RESTRICT,
                ADD COLUMN contact_message_id uuid NULL CONSTRAINT complaints_contact_message_id_unique UNIQUE REFERENCES contact_messages (id) ON DELETE RESTRICT,
                ADD COLUMN clinical boolean NOT NULL DEFAULT false,
                ADD COLUMN urgent_at timestamptz(6) NULL,
                ADD COLUMN urgent_seen_at timestamptz(6) NULL,
                ADD COLUMN urgent_seen_by uuid NULL REFERENCES users (id) ON DELETE SET NULL,
                ADD COLUMN first_reply_at timestamptz(6) NULL,
                ADD COLUMN resolved_at timestamptz(6) NULL,
                ADD COLUMN reopened_count smallint NOT NULL DEFAULT 0,
                ADD COLUMN soon_told_at timestamptz(6) NULL,
                ADD COLUMN late_told_at timestamptz(6) NULL;
            ALTER TABLE complaint_events
                ADD COLUMN changed text[] NOT NULL DEFAULT '{}',
                ADD COLUMN seq bigint GENERATED ALWAYS AS IDENTITY;
            SQL);
        // An old end may have had no answer, and no place for its time.
        DB::update("UPDATE complaints SET resolution_enc = coalesce(resolution_enc, ?), resolved_at = coalesce(closed_at, updated_at) WHERE status IN ('resolved','closed')", [Crypt::encryptString('not recorded')]);
        DB::update("UPDATE complaints SET closed_at = NULL WHERE status <> 'closed'");

        DB::unprepared(<<<'SQL'
            ALTER TABLE complaints
                ADD CONSTRAINT complaints_answer_check CHECK (status NOT IN ('resolved','closed') OR (resolution_enc IS NOT NULL AND resolved_at IS NOT NULL)),
                ADD CONSTRAINT complaints_reopened_check CHECK (status = 'closed' OR closed_at IS NULL),
                ADD CONSTRAINT complaints_reopened_count_check CHECK (reopened_count >= 0),
                ADD CONSTRAINT complaints_urgent_seen_check CHECK (urgent_seen_at IS NULL OR (urgent_at IS NOT NULL AND urgent_seen_at >= urgent_at));
            CREATE INDEX complaints_about_doctor_index ON complaints (about_doctor_id, created_at DESC) WHERE about_doctor_id IS NOT NULL;
            CREATE INDEX complaints_about_user_id_index ON complaints (about_user_id) WHERE about_user_id IS NOT NULL;
            CREATE INDEX complaints_urgent_index ON complaints (urgent_at) WHERE urgent_at IS NOT NULL AND urgent_seen_at IS NULL;
            CREATE INDEX complaints_urgent_seen_by_index ON complaints (urgent_seen_by);
            -- Q: the newest line of a case (asked at every commit).
            CREATE INDEX complaint_events_complaint_seq_index ON complaint_events (complaint_id, seq DESC);

            CREATE OR REPLACE FUNCTION complaint_party(c complaints, login uuid) RETURNS boolean
            LANGUAGE sql STABLE AS $$
                SELECT EXISTS (
                    SELECT 1 FROM users me JOIN users other ON other.id = me.id OR other.phone_hash = me.phone_hash
                     WHERE me.id = login AND (
                        other.id = c.about_user_id
                        OR other.id IN (SELECT d.user_id FROM doctors d WHERE d.id = c.about_doctor_id
                            OR d.id = (SELECT k.doctor_id FROM consults k WHERE k.id = c.consult_id)
                            OR d.id = (SELECT b.doctor_id FROM bookings b WHERE b.id = c.booking_id))
                        OR (c.contact_message_id IS NULL AND other.id = c.raised_by)))
                OR (c.contact_message_id IS NOT NULL AND EXISTS (
                    SELECT 1 FROM users me JOIN contact_messages m ON m.phone_hash = me.phone_hash
                     WHERE me.id = login AND m.id = c.contact_message_id));
            $$;

            CREATE OR REPLACE FUNCTION complaints_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                -- The doctor of the visit, unless it is this doctor who files. Asked at filing, and again when the visit is found out later.
                IF NEW.about_doctor_id IS NULL AND (TG_OP = 'INSERT' OR NEW.consult_id IS DISTINCT FROM OLD.consult_id OR NEW.booking_id IS DISTINCT FROM OLD.booking_id) THEN
                    SELECT d.id INTO NEW.about_doctor_id FROM doctors d WHERE d.user_id IS DISTINCT FROM NEW.raised_by
                       AND d.id = coalesce((SELECT doctor_id FROM consults WHERE id = NEW.consult_id), (SELECT doctor_id FROM bookings WHERE id = NEW.booking_id));
                END IF;
                IF NEW.assigned_to IS NOT NULL AND complaint_party(NEW, NEW.assigned_to) THEN
                    RAISE EXCEPTION 'complaint %: nobody handles their own case', NEW.number USING ERRCODE = 'restrict_violation';
                END IF;

                IF TG_OP = 'INSERT' THEN
                    IF NEW.status <> 'open' OR NEW.resolution_enc IS NOT NULL OR NEW.reopened_count <> 0 OR NEW.closed_at IS NOT NULL OR NEW.resolved_at IS NOT NULL THEN
                        RAISE EXCEPTION 'complaint %: a new one starts as open', NEW.number USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.contact_message_id IS NOT NULL THEN
                        IF NOT support_has_role(NEW.raised_by, ARRAY['ADM','ML']) THEN
                            RAISE EXCEPTION 'complaint %: only an admin or the medical lead opens it from the contact page', NEW.number USING ERRCODE = 'restrict_violation';
                        END IF;
                        IF NOT EXISTS (SELECT 1 FROM contact_messages m WHERE m.id = NEW.contact_message_id AND m.body_enc = NEW.description_enc) THEN
                            RAISE EXCEPTION 'complaint %: the words of the contact page are taken over as they are', NEW.number USING ERRCODE = 'restrict_violation';
                        END IF;
                    END IF;
                    RETURN NEW;
                END IF;

                IF NEW.number IS DISTINCT FROM OLD.number OR NEW.raised_by IS DISTINCT FROM OLD.raised_by OR NEW.person_id IS DISTINCT FROM OLD.person_id
                   OR (OLD.consult_id IS NOT NULL AND NEW.consult_id IS DISTINCT FROM OLD.consult_id)
                   OR (OLD.booking_id IS NOT NULL AND NEW.booking_id IS DISTINCT FROM OLD.booking_id)
                   OR NEW.contact_message_id IS DISTINCT FROM OLD.contact_message_id
                   OR NEW.description_enc IS DISTINCT FROM OLD.description_enc OR NEW.created_at IS DISTINCT FROM OLD.created_at THEN
                    RAISE EXCEPTION 'complaint %: what was filed never changes', OLD.number USING ERRCODE = 'restrict_violation';
                END IF;
                -- Found out later, once: only a visit of the same person, and consult and booking belong together.
                IF (NEW.consult_id IS DISTINCT FROM OLD.consult_id AND NOT EXISTS (
                        SELECT 1 FROM consults k WHERE k.id = NEW.consult_id
                           AND k.person_id = coalesce(NEW.person_id, k.person_id) AND k.booking_id = coalesce(NEW.booking_id, k.booking_id)))
                   OR (NEW.booking_id IS DISTINCT FROM OLD.booking_id AND NOT EXISTS (
                        SELECT 1 FROM bookings k WHERE k.id = NEW.booking_id AND k.person_id = coalesce(NEW.person_id, k.person_id)
                           AND (NEW.consult_id IS NULL OR k.id = (SELECT booking_id FROM consults WHERE id = NEW.consult_id)))) THEN
                    RAISE EXCEPTION 'complaint %: this visit is not one of the person the complaint is for', OLD.number USING ERRCODE = 'restrict_violation';
                END IF;

                IF NEW.status IS DISTINCT FROM OLD.status AND NOT (
                    (OLD.status = 'open' AND NEW.status IN ('acknowledged','investigating','escalated','resolved'))
                    OR (OLD.status = 'acknowledged' AND NEW.status IN ('investigating','escalated','resolved'))
                    OR (OLD.status = 'investigating' AND NEW.status IN ('escalated','resolved'))
                    OR (OLD.status = 'escalated' AND NEW.status IN ('investigating','resolved'))
                    OR (OLD.status = 'resolved' AND NEW.status IN ('closed','investigating'))
                    OR (OLD.status = 'closed' AND NEW.status = 'investigating')) THEN
                    RAISE EXCEPTION 'complaint % may not move from % to %', OLD.number, OLD.status, NEW.status USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.status IN ('resolved','closed') AND NEW.status = 'investigating' THEN
                    IF NEW.reopened_count <> OLD.reopened_count + 1 THEN
                        RAISE EXCEPTION 'complaint %: a reopening is counted', OLD.number USING ERRCODE = 'check_violation';
                    END IF;
                ELSIF NEW.due_at IS DISTINCT FROM OLD.due_at OR NEW.reopened_count <> OLD.reopened_count THEN
                    RAISE EXCEPTION 'complaint %: the date changes only when it is reopened', OLD.number USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER complaints_guard BEFORE INSERT OR UPDATE ON complaints
                FOR EACH ROW EXECUTE FUNCTION complaints_guard();

            -- A line belongs to the transaction it was written in. A party writes none, except whoever filed: lines the person sees, about
            -- nothing but the state and the new date (accept, reopen).
            CREATE OR REPLACE FUNCTION complaint_events_insert_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE c complaints;
            BEGIN
                NEW.created_at := transaction_timestamp();
                SELECT * INTO c FROM complaints WHERE id = NEW.complaint_id;
                IF FOUND AND complaint_party(c, NEW.by_user_id) AND NOT (
                    NEW.by_user_id = c.raised_by AND c.contact_message_id IS NULL AND NEW.visible_to_patient AND NEW.changed <@ ARRAY['due_at']) THEN
                    RAISE EXCEPTION 'complaint %: a party writes no line of ours', c.number USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER complaint_events_insert_guard BEFORE INSERT ON complaint_events
                FOR EACH ROW EXECUTE FUNCTION complaint_events_insert_guard();

            -- At the commit: the newest line names the state, and every field that decides who reads the case, who handles it, what we answered
            -- or when it is late was changed only with a line of this same transaction that names it.
            CREATE OR REPLACE FUNCTION complaints_trace_check() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE case_id uuid; no text; now_status text; last_status text; fields text[] := '{}';
            BEGIN
                case_id := CASE WHEN TG_TABLE_NAME = 'complaints' THEN NEW.id ELSE (to_jsonb(NEW) ->> 'complaint_id')::uuid END;
                SELECT status, number INTO now_status, no FROM complaints WHERE id = case_id;
                IF NOT FOUND THEN
                    RETURN NULL;
                END IF;
                SELECT to_status INTO last_status FROM complaint_events WHERE complaint_id = case_id ORDER BY seq DESC LIMIT 1;
                IF last_status IS DISTINCT FROM now_status THEN
                    RAISE EXCEPTION 'complaint %: state % is not what the last line of its history says (%)', no, now_status, last_status USING ERRCODE = 'check_violation';
                END IF;
                IF TG_TABLE_NAME = 'complaints' AND TG_OP = 'UPDATE' THEN
                    IF NEW.category IS DISTINCT FROM OLD.category THEN fields := fields || 'category'::text; END IF;
                    IF NEW.clinical IS DISTINCT FROM OLD.clinical THEN fields := fields || 'clinical'::text; END IF;
                    IF NEW.due_at IS DISTINCT FROM OLD.due_at THEN fields := fields || 'due_at'::text; END IF;
                    IF NEW.consult_id IS DISTINCT FROM OLD.consult_id THEN fields := fields || 'consult_id'::text; END IF;
                    IF NEW.booking_id IS DISTINCT FROM OLD.booking_id THEN fields := fields || 'booking_id'::text; END IF;
                    IF NEW.about_doctor_id IS DISTINCT FROM OLD.about_doctor_id THEN fields := fields || 'about_doctor_id'::text; END IF;
                    IF NEW.about_user_id IS DISTINCT FROM OLD.about_user_id THEN fields := fields || 'about_user_id'::text; END IF;
                    IF NEW.assigned_to IS DISTINCT FROM OLD.assigned_to THEN fields := fields || 'assigned_to'::text; END IF;
                    IF NEW.resolution_enc IS DISTINCT FROM OLD.resolution_enc THEN fields := fields || 'answer'::text; END IF;
                    IF cardinality(fields) > 0 AND NOT EXISTS (
                        SELECT 1 FROM complaint_events e WHERE e.complaint_id = case_id
                           AND e.created_at = transaction_timestamp() AND e.changed @> fields
                           AND (NOT 'answer' = ANY (fields) OR e.note_enc IS NOT NULL)
                           AND (NOT ((OLD.clinical AND NOT NEW.clinical) OR fields && ARRAY['consult_id','booking_id'])
                                OR support_has_role(e.by_user_id, ARRAY['ML','ADM']))) THEN
                        RAISE EXCEPTION 'complaint %: % changed without its line', no, fields USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER complaints_trace_check AFTER INSERT OR UPDATE ON complaints
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION complaints_trace_check();
            CREATE CONSTRAINT TRIGGER complaint_events_trace_check AFTER INSERT ON complaint_events
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION complaints_trace_check();

            CREATE TABLE complaint_statements (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                complaint_id uuid NOT NULL REFERENCES complaints (id) ON DELETE CASCADE,
                doctor_id uuid NOT NULL REFERENCES doctors (id) ON DELETE RESTRICT,
                question_enc text NOT NULL,
                names_visit boolean NOT NULL DEFAULT false,
                asked_by uuid NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
                asked_at timestamptz(6) NOT NULL,
                answer_by timestamptz(6) NOT NULL,
                answer_enc text NULL,
                answered_at timestamptz(6) NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT complaint_statements_answer_pair_check CHECK ((answer_enc IS NULL) = (answered_at IS NULL)),
                CONSTRAINT complaint_statements_answer_by_check CHECK (answer_by > asked_at)
            );
            CREATE INDEX complaint_statements_complaint_index ON complaint_statements (complaint_id, asked_at);
            -- Q: my questions, newest first (the doctor).
            CREATE INDEX complaint_statements_doctor_index ON complaint_statements (doctor_id, asked_at DESC, id DESC);
            CREATE INDEX complaint_statements_asked_by_index ON complaint_statements (asked_by);
            CREATE OR REPLACE FUNCTION complaint_statements_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.answered_at IS NOT NULL OR NEW.answered_at IS NULL OR NEW.question_enc IS DISTINCT FROM OLD.question_enc
                   OR NEW.doctor_id IS DISTINCT FROM OLD.doctor_id OR NEW.complaint_id IS DISTINCT FROM OLD.complaint_id
                   OR NEW.names_visit IS DISTINCT FROM OLD.names_visit OR NEW.asked_by IS DISTINCT FROM OLD.asked_by
                   OR NEW.asked_at IS DISTINCT FROM OLD.asked_at OR NEW.answer_by IS DISTINCT FROM OLD.answer_by THEN
                    RAISE EXCEPTION 'complaint_statements: one question, one answer, nothing else changes' USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER complaint_statements_guard BEFORE UPDATE ON complaint_statements
                FOR EACH ROW EXECUTE FUNCTION complaint_statements_guard();

            -- Who may ask is who reads the words (decisions 29 and 30); that a supervisor has the shift of the visit is asked by the policy.
            CREATE OR REPLACE FUNCTION complaint_statements_insert_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE c complaints; may text[];
            BEGIN
                -- Nobody moves the case to its end, or to another doctor, while the question is written.
                SELECT * INTO c FROM complaints WHERE id = NEW.complaint_id FOR SHARE;
                IF NOT FOUND THEN
                    RETURN NEW; -- the foreign key says it
                END IF;
                IF NEW.doctor_id IS DISTINCT FROM c.about_doctor_id THEN
                    RAISE EXCEPTION 'complaint %: only the doctor it is about is asked', c.number USING ERRCODE = 'restrict_violation';
                END IF;
                IF complaint_party(c, NEW.asked_by) THEN
                    RAISE EXCEPTION 'complaint %: a party asks nothing', c.number USING ERRCODE = 'restrict_violation';
                END IF;
                may := CASE
                    WHEN c.category IN ('staff_conduct','privacy') THEN ARRAY['ADM']
                    WHEN c.contact_message_id IS NOT NULL THEN ARRAY['ADM','ML']
                    WHEN c.clinical THEN ARRAY['ADM','ML','SUP']
                    ELSE ARRAY['ADM','OPS','SUP'] END;
                IF NOT support_has_role(NEW.asked_by, may) OR (NEW.names_visit AND NOT support_has_role(NEW.asked_by, ARRAY['ADM','ML'])) THEN
                    RAISE EXCEPTION 'complaint %: this login may not ask the doctor', c.number USING ERRCODE = 'restrict_violation';
                END IF;
                IF c.status IN ('resolved','closed') THEN
                    RAISE EXCEPTION 'complaint %: it has its answer, nobody is asked any more', c.number USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.answer_enc IS NOT NULL OR NEW.answered_at IS NOT NULL THEN
                    RAISE EXCEPTION 'complaint %: a question starts without an answer', c.number USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER complaint_statements_insert_guard BEFORE INSERT ON complaint_statements
                FOR EACH ROW EXECUTE FUNCTION complaint_statements_insert_guard();

            -- F10: a case with its lines may go one day, through one door (015020).
            CREATE OR REPLACE FUNCTION complaints_delete_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM support_case_may_go('complaints', OLD.closed_at, OLD.person_id, OLD.consult_id, OLD.raised_by,
                    (SELECT phone_hash FROM contact_messages WHERE id = OLD.contact_message_id));
                RETURN OLD;
            END;
            $$;
            CREATE TRIGGER complaints_delete_guard BEFORE DELETE ON complaints
                FOR EACH ROW EXECUTE FUNCTION complaints_delete_guard();
            CREATE OR REPLACE FUNCTION complaint_lines_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE c record;
            BEGIN
                IF TG_OP <> 'DELETE' THEN
                    RAISE EXCEPTION 'append-only table %: % refused', TG_TABLE_NAME, TG_OP USING ERRCODE = 'restrict_violation';
                END IF;
                SELECT x.closed_at, x.person_id, x.consult_id, x.raised_by, m.phone_hash INTO c
                  FROM complaints x LEFT JOIN contact_messages m ON m.id = x.contact_message_id WHERE x.id = OLD.complaint_id;
                IF FOUND THEN
                    PERFORM support_case_may_go('append-only table ' || TG_TABLE_NAME, c.closed_at, c.person_id, c.consult_id, c.raised_by, c.phone_hash);
                END IF;
                RETURN OLD;
            END;
            $$;
            DROP TRIGGER complaint_events_append_only ON complaint_events;
            CREATE TRIGGER complaint_events_append_only BEFORE UPDATE OR DELETE ON complaint_events
                FOR EACH ROW EXECUTE FUNCTION complaint_lines_guard();
            CREATE TRIGGER complaint_statements_delete_guard BEFORE DELETE ON complaint_statements
                FOR EACH ROW EXECUTE FUNCTION complaint_lines_guard();

            CREATE OR REPLACE FUNCTION contact_messages_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.is_sample AND coalesce(current_setting('dorodi.sample_reset', true), '') = 'on' THEN
                        RETURN OLD;
                    END IF;
                    IF OLD.topic = 'complaint' OR OLD.handed_over_at IS NOT NULL THEN
                        PERFORM support_case_may_go('contact_messages', OLD.done_at, NULL, NULL, NULL, OLD.phone_hash);
                    ELSIF OLD.done_at IS NULL THEN
                        RAISE EXCEPTION 'contact message %: nobody has ended it', OLD.number USING ERRCODE = 'restrict_violation';
                    ELSIF support_on_hold(NULL, NULL, NULL, OLD.phone_hash) THEN
                        RAISE EXCEPTION 'contact message %: a legal hold stands on it', OLD.number USING ERRCODE = 'restrict_violation';
                    END IF;
                    RETURN OLD;
                END IF;

                IF NEW.number IS DISTINCT FROM OLD.number OR NEW.topic IS DISTINCT FROM OLD.topic OR NEW.body_enc IS DISTINCT FROM OLD.body_enc
                   OR NEW.name_enc IS DISTINCT FROM OLD.name_enc OR NEW.phone_hash IS DISTINCT FROM OLD.phone_hash OR NEW.phone_enc IS DISTINCT FROM OLD.phone_enc
                   OR NEW.email_enc IS DISTINCT FROM OLD.email_enc OR NEW.locale IS DISTINCT FROM OLD.locale OR NEW.is_sample IS DISTINCT FROM OLD.is_sample
                   OR (NEW.video_id IS NOT NULL AND NEW.video_id IS DISTINCT FROM OLD.video_id) OR NEW.created_at IS DISTINCT FROM OLD.created_at THEN
                    RAISE EXCEPTION 'contact message %: what was written never changes', OLD.number USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.handed_over_at IS NOT NULL AND NEW.handed_over_at IS DISTINCT FROM OLD.handed_over_at THEN
                    RAISE EXCEPTION 'contact message %: it was handed over, that stays', OLD.number USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.done_at IS NOT NULL AND (NEW.status IS DISTINCT FROM OLD.status OR NEW.outcome_note_enc IS DISTINCT FROM OLD.outcome_note_enc) THEN
                    RAISE EXCEPTION 'contact message %: it has ended', OLD.number USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.topic = 'complaint' OR NEW.handed_over_at IS NOT NULL THEN
                    IF NEW.assigned_to IS NOT NULL AND (NEW.assigned_to IS DISTINCT FROM OLD.assigned_to OR NEW.handed_over_at IS DISTINCT FROM OLD.handed_over_at)
                       AND NOT support_has_role(NEW.assigned_to, ARRAY['ADM','ML']) THEN
                        RAISE EXCEPTION 'contact message %: only an admin or the medical lead takes a complaint', OLD.number USING ERRCODE = 'restrict_violation';
                    END IF;
                    IF NEW.status IS DISTINCT FROM OLD.status AND NEW.status = 'done' AND NOT EXISTS (SELECT 1 FROM complaints c WHERE c.contact_message_id = NEW.id)
                       AND (NEW.topic = 'complaint' OR NOT support_has_role(NEW.done_by, ARRAY['ADM','ML'])) THEN
                        RAISE EXCEPTION 'contact message %: a complaint ends only as a real complaint', OLD.number USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.status IS DISTINCT FROM OLD.status AND NEW.status = 'spam' AND NOT support_has_role(NEW.done_by, ARRAY['ADM']) THEN
                        RAISE EXCEPTION 'contact message %: only an admin calls a complaint spam', OLD.number USING ERRCODE = 'restrict_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER contact_messages_guard BEFORE UPDATE OR DELETE ON contact_messages
                FOR EACH ROW EXECUTE FUNCTION contact_messages_guard();
            SQL);
    }

    /** Stops while a row says what the old tables could not hold: nothing is lost silently. */
    public function down(): void
    {
        $this->stopWhen("SELECT nullif(count(*), 0) FROM complaints WHERE category = 'staff_conduct' OR contact_message_id IS NOT NULL OR about_user_id IS NOT NULL", 'complaints about our people, or from the contact page');
        $this->stopWhen('SELECT nullif(count(*), 0) FROM complaint_statements', 'questions to doctors');
        $this->stopWhen('SELECT nullif(count(*), 0) FROM complaint_events WHERE cardinality(changed) > 0', 'lines that name fields');

        DB::unprepared(<<<'SQL'
            DROP TRIGGER contact_messages_guard ON contact_messages;
            DROP FUNCTION contact_messages_guard();
            DROP TABLE complaint_statements;
            DROP FUNCTION complaint_statements_guard();
            DROP FUNCTION complaint_statements_insert_guard();
            DROP TRIGGER complaint_events_append_only ON complaint_events;
            CREATE TRIGGER complaint_events_append_only BEFORE UPDATE OR DELETE ON complaint_events
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            DROP FUNCTION complaint_lines_guard();
            DROP TRIGGER complaints_delete_guard ON complaints;
            DROP FUNCTION complaints_delete_guard();
            DROP TRIGGER complaint_events_trace_check ON complaint_events;
            DROP TRIGGER complaints_trace_check ON complaints;
            DROP FUNCTION complaints_trace_check();
            DROP TRIGGER complaint_events_insert_guard ON complaint_events;
            DROP FUNCTION complaint_events_insert_guard();
            DROP TRIGGER complaints_guard ON complaints;
            DROP FUNCTION complaints_guard();
            DROP FUNCTION complaint_party(complaints, uuid);

            DROP INDEX complaint_events_complaint_seq_index, complaints_about_doctor_index, complaints_about_user_id_index, complaints_urgent_index;
            ALTER TABLE complaint_events DROP COLUMN changed, DROP COLUMN seq;
            ALTER TABLE complaints
                DROP CONSTRAINT complaints_answer_check, DROP CONSTRAINT complaints_reopened_check, DROP CONSTRAINT complaints_reopened_count_check,
                DROP CONSTRAINT complaints_urgent_seen_check,
                DROP COLUMN about_doctor_id, DROP COLUMN about_user_id, DROP COLUMN contact_message_id, DROP COLUMN clinical, DROP COLUMN urgent_at,
                DROP COLUMN urgent_seen_at, DROP COLUMN urgent_seen_by, DROP COLUMN first_reply_at, DROP COLUMN resolved_at, DROP COLUMN reopened_count,
                DROP COLUMN soon_told_at, DROP COLUMN late_told_at;
            DROP SEQUENCE complaint_number_seq;
            SQL);
        DB::unprepared('ALTER TABLE complaints DROP CONSTRAINT complaints_category_check,
            ADD CONSTRAINT complaints_category_check CHECK (category IN ('.self::OLD_TOPICS.'))');
    }

    /** $sql answers what is in the way, or null. */
    private function stopWhen(string $sql, string $why): void
    {
        $held = DB::scalar($sql);
        if ($held !== null) {
            throw new RuntimeException("migration 015025 stops, nothing was changed: {$why} ({$held})");
        }
    }
};
