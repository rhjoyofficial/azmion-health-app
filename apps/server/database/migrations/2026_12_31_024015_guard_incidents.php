<?php

declare(strict_types=1);

use App\Core\Database\RowVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Incidents (plan-WP-24 "Database first", 024015; decisions 15 and 16). The number comes from 019040.
 *
 * - What was reported never changes: number, reporter, links, kind, first words. Patient and shift come from the consult.
 * - How bad it was may only turn out worse, while it is open, with a line of its own that keeps the word before.
 * - The way: reported, investigating (needs a person), action_taken (with the cause and what was done), closed; back only from closed.
 * - Nobody looks into their own case, incident_party(): not the doctor of the consult nor anybody
 *   who was in the call, not whoever opened the emergency access, not the
 *   patient, not a party of the complaint; each also not with another login on the same number. They write no line either, but the first.
 * - Every step, and every change of who has it, has its line in the history, asked at the commit by the order in which they were written.
 * - An incident goes only through one door, `dorodi.incident_retention`, a year or more after it was closed and with no legal hold on it.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Before this migration nothing moved an incident; a row that says something else was written by hand.
        $this->stopWhen("SELECT string_agg(number, ', ') FROM incidents WHERE status <> 'reported' OR investigator_id IS NOT NULL", 'an incident is not in its first state any more');

        DB::unprepared(<<<'SQL'
            ALTER TABLE incidents
                ADD COLUMN duty_shift_id uuid NULL CONSTRAINT incidents_duty_shift_id_foreign REFERENCES duty_shifts (id) ON DELETE RESTRICT,
                ADD COLUMN complaint_id uuid NULL CONSTRAINT incidents_complaint_id_unique UNIQUE CONSTRAINT incidents_complaint_id_foreign REFERENCES complaints (id) ON DELETE SET NULL,
                ADD COLUMN emergency_access_id uuid NULL CONSTRAINT incidents_emergency_access_id_unique UNIQUE CONSTRAINT incidents_emergency_access_id_foreign REFERENCES emergency_accesses (id) ON DELETE RESTRICT;
            CREATE OR REPLACE FUNCTION incident_severity_rank(severity text) RETURNS integer
            LANGUAGE sql IMMUTABLE AS $$ SELECT array_position(ARRAY['near_miss','low','moderate','severe','death'], severity) $$;
            ALTER TABLE incident_events ADD COLUMN seq bigint GENERATED ALWAYS AS IDENTITY, ADD COLUMN from_severity text NULL, ADD COLUMN to_severity text NULL,
                ADD CONSTRAINT incident_events_severity_check CHECK ((from_severity IS NULL AND to_severity IS NULL)
                    OR coalesce(note_enc IS NOT NULL AND incident_severity_rank(to_severity) > incident_severity_rank(from_severity), false));
            UPDATE incidents i SET person_id = c.person_id, duty_shift_id = c.duty_shift_id FROM consults c WHERE c.id = i.consult_id;

            ALTER TABLE incidents
                ADD CONSTRAINT incidents_finding_check CHECK (status NOT IN ('action_taken','closed') OR (root_cause_enc IS NOT NULL AND actions_enc IS NOT NULL)),
                ADD CONSTRAINT incidents_open_check CHECK (status = 'closed' OR closed_at IS NULL);
            -- Q: the list, newest first; and the one of a supervisor, for the shifts they ran.
            CREATE INDEX incidents_created_index ON incidents (created_at DESC, id DESC);
            CREATE INDEX incidents_duty_shift_index ON incidents (duty_shift_id, created_at DESC, id DESC);
            -- Q: the newest line of one (asked at every commit), and its history in order.
            CREATE INDEX incident_events_incident_seq_index ON incident_events (incident_id, seq DESC);

            CREATE OR REPLACE FUNCTION incident_party(i incidents, login uuid) RETURNS boolean
            LANGUAGE sql STABLE AS $$
                SELECT EXISTS (
                    SELECT 1 FROM users me JOIN users other ON other.id = me.id OR other.phone_hash = me.phone_hash
                     WHERE me.id = login AND (
                        other.id = (SELECT d.user_id FROM consults k JOIN doctors d ON d.id = k.doctor_id WHERE k.id = i.consult_id)
                        OR other.id = (SELECT e.user_id FROM emergency_accesses e WHERE e.id = i.emergency_access_id)
                        OR other.id = (SELECT p.user_id FROM persons p WHERE p.id = i.person_id)))
                OR EXISTS (
                    SELECT 1 FROM call_sessions s JOIN call_participants p ON p.call_session_id = s.id JOIN users other ON other.id = p.user_id JOIN users me ON me.id = login
                     WHERE s.consult_id = i.consult_id AND (other.id = me.id OR other.phone_hash = me.phone_hash))
                OR EXISTS (SELECT 1 FROM complaints c WHERE c.id = i.complaint_id AND complaint_party(c, login));
            $$;

            CREATE OR REPLACE FUNCTION incidents_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE visit record;
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.status IN ('investigating','action_taken','closed') OR (NEW.investigator_id IS NOT NULL)
                       OR NEW.root_cause_enc IS NOT NULL OR NEW.actions_enc IS NOT NULL OR NEW.closed_at IS NOT NULL THEN
                        RAISE EXCEPTION 'incident %: a new one starts as reported', NEW.number USING ERRCODE = 'check_violation';
                    END IF;
                    SELECT person_id, duty_shift_id INTO visit FROM consults WHERE id = NEW.consult_id;
                    IF FOUND THEN
                        IF NEW.person_id IS NOT NULL AND NEW.person_id <> visit.person_id THEN
                            RAISE EXCEPTION 'incident %: this is not the patient of the consult', NEW.number USING ERRCODE = 'restrict_violation';
                        END IF;
                        NEW.person_id := visit.person_id;
                        NEW.duty_shift_id := coalesce(NEW.duty_shift_id, visit.duty_shift_id);
                    END IF;
                    RETURN NEW;
                END IF;

                -- The link to a complaint goes only with the complaint, at the end of its years.
                IF NEW.number IS DISTINCT FROM OLD.number OR NEW.reported_by IS DISTINCT FROM OLD.reported_by OR NEW.consult_id IS DISTINCT FROM OLD.consult_id
                   OR NEW.person_id IS DISTINCT FROM OLD.person_id OR NEW.duty_shift_id IS DISTINCT FROM OLD.duty_shift_id
                   OR NEW.emergency_access_id IS DISTINCT FROM OLD.emergency_access_id
                   OR NEW.category IS DISTINCT FROM OLD.category OR NEW.description_enc IS DISTINCT FROM OLD.description_enc
                   OR NEW.created_at IS DISTINCT FROM OLD.created_at
                   OR (NEW.complaint_id IS DISTINCT FROM OLD.complaint_id AND (NEW.complaint_id IS NOT NULL OR EXISTS (SELECT 1 FROM complaints WHERE id = OLD.complaint_id))) THEN
                    RAISE EXCEPTION 'incident %: what was reported never changes', OLD.number USING ERRCODE = 'restrict_violation';
                END IF;

                IF NEW.severity IS DISTINCT FROM OLD.severity THEN
                    IF OLD.status = 'closed' THEN
                        RAISE EXCEPTION 'incident % is closed: it is opened again before it turns out worse', OLD.number USING ERRCODE = 'check_violation';
                    ELSIF incident_severity_rank(NEW.severity) <= incident_severity_rank(OLD.severity) THEN
                        RAISE EXCEPTION 'incident %: it may only turn out worse, not go from % to %', OLD.number, OLD.severity, NEW.severity USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                IF NEW.status IS DISTINCT FROM OLD.status AND NOT (
                    (OLD.status = 'reported' AND NEW.status = 'investigating')
                    OR (OLD.status = 'investigating' AND NEW.status = 'action_taken')
                    OR (OLD.status = 'action_taken' AND NEW.status = 'closed')
                    OR (OLD.status = 'closed' AND NEW.status = 'investigating')) THEN
                    RAISE EXCEPTION 'incident % may not move from % to %', OLD.number, OLD.status, NEW.status USING ERRCODE = 'check_violation';
                END IF;
                IF (NEW.root_cause_enc IS DISTINCT FROM OLD.root_cause_enc OR NEW.actions_enc IS DISTINCT FROM OLD.actions_enc)
                   AND NOT (OLD.status = 'investigating' AND NEW.status = 'action_taken') THEN
                    RAISE EXCEPTION 'incident %: cause and action are written with the step that says them', OLD.number USING ERRCODE = 'check_violation';
                END IF;

                -- A login that is gone leaves the place empty (ON DELETE SET NULL); nothing else does.
                IF (NEW.status = 'investigating' AND NEW.investigator_id IS NULL AND (OLD.investigator_id IS NULL OR EXISTS (SELECT 1 FROM users WHERE id = OLD.investigator_id)))
                   OR (NEW.investigator_id IS DISTINCT FROM OLD.investigator_id AND NEW.status <> 'investigating'
                       AND (NEW.investigator_id IS NOT NULL OR EXISTS (SELECT 1 FROM users WHERE id = OLD.investigator_id))) THEN
                    RAISE EXCEPTION 'incident %: this step needs somebody who investigates', OLD.number USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.investigator_id IS NOT NULL AND (NEW.investigator_id IS DISTINCT FROM OLD.investigator_id OR NEW.status IS DISTINCT FROM OLD.status)
                   AND incident_party(NEW, NEW.investigator_id) THEN
                    RAISE EXCEPTION 'incident %: nobody looks into their own case', OLD.number USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER incidents_guard BEFORE INSERT OR UPDATE ON incidents
                FOR EACH ROW EXECUTE FUNCTION incidents_guard();

            -- A line belongs to the transaction it was written in.
            CREATE OR REPLACE FUNCTION incident_events_insert_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE i incidents;
            BEGIN
                NEW.created_at := transaction_timestamp();
                SELECT * INTO i FROM incidents WHERE id = NEW.incident_id;
                IF FOUND AND NEW.from_status IS NOT NULL AND incident_party(i, NEW.by_user_id) THEN
                    RAISE EXCEPTION 'incident %: nobody looks into their own case', i.number USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER incident_events_insert_guard BEFORE INSERT ON incident_events
                FOR EACH ROW EXECUTE FUNCTION incident_events_insert_guard();

            -- At the commit: the newest line names the state, and a step or another investigator was written with a line of this same
            -- transaction; whoever takes it writes that line themselves.
            CREATE OR REPLACE FUNCTION incidents_trace_check() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE case_id uuid; no text; now_status text; last_status text; now_severity text; last_severity text;
            BEGIN
                case_id := CASE WHEN TG_TABLE_NAME = 'incidents' THEN NEW.id ELSE (to_jsonb(NEW) ->> 'incident_id')::uuid END;
                SELECT status, number, severity INTO now_status, no, now_severity FROM incidents WHERE id = case_id;
                IF NOT FOUND THEN
                    RETURN NULL;
                END IF;
                SELECT to_status INTO last_status FROM incident_events WHERE incident_id = case_id ORDER BY seq DESC LIMIT 1;
                IF last_status IS DISTINCT FROM now_status THEN
                    RAISE EXCEPTION 'incident %: state % is not what the last line says (%)', no, now_status, last_status USING ERRCODE = 'check_violation';
                END IF;
                IF TG_TABLE_NAME = 'incidents' AND TG_OP = 'UPDATE' THEN
                    IF (NEW.status IS DISTINCT FROM OLD.status OR (NEW.investigator_id IS NOT NULL AND NEW.investigator_id IS DISTINCT FROM OLD.investigator_id))
                       AND NOT EXISTS (
                        SELECT 1 FROM incident_events e WHERE e.incident_id = case_id AND e.created_at = transaction_timestamp()
                           AND e.from_status = OLD.status AND e.to_status = NEW.status
                           AND (NEW.investigator_id IS NOT DISTINCT FROM OLD.investigator_id OR e.by_user_id = NEW.investigator_id)) THEN
                        RAISE EXCEPTION 'incident %: changed without its line', no USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.severity IS DISTINCT FROM OLD.severity AND NOT EXISTS (SELECT 1 FROM incident_events e WHERE e.incident_id = case_id
                       AND e.created_at = transaction_timestamp() AND e.from_severity = OLD.severity AND e.to_severity = NEW.severity) THEN
                        RAISE EXCEPTION 'incident %: changed without its line', no USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                SELECT to_severity INTO last_severity FROM incident_events WHERE incident_id = case_id AND to_severity IS NOT NULL ORDER BY seq DESC LIMIT 1;
                IF last_severity <> now_severity THEN
                    RAISE EXCEPTION 'incident %: how bad it was is not what the last line says (%)', no, last_severity USING ERRCODE = 'check_violation';
                END IF;
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER incidents_trace_check AFTER INSERT OR UPDATE ON incidents
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION incidents_trace_check();
            CREATE CONSTRAINT TRIGGER incident_events_trace_check AFTER INSERT ON incident_events
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION incidents_trace_check();

            CREATE OR REPLACE FUNCTION incident_may_go(what text, i incidents) RETURNS void
            LANGUAGE plpgsql AS $$
            BEGIN
                IF coalesce(current_setting('dorodi.sample_reset', true), '') = 'on' AND EXISTS (SELECT 1 FROM users WHERE id = i.reported_by AND is_sample) THEN
                    RETURN;
                END IF;
                IF coalesce(current_setting('dorodi.incident_retention', true), '') <> 'on' THEN
                    RAISE EXCEPTION '%: rows leave only by retention', what USING ERRCODE = 'restrict_violation';
                END IF;
                IF i.closed_at IS NULL OR i.closed_at > now() - interval '1 year' THEN
                    RAISE EXCEPTION '%: open, or closed less than a year ago', what USING ERRCODE = 'restrict_violation';
                END IF;
                IF support_on_hold(i.person_id, i.consult_id, NULL, NULL) THEN
                    RAISE EXCEPTION '%: a legal hold stands on it', what USING ERRCODE = 'restrict_violation';
                END IF;
            END;
            $$;
            CREATE OR REPLACE FUNCTION incidents_delete_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM incident_may_go('incidents', OLD);
                RETURN OLD;
            END;
            $$;
            CREATE TRIGGER incidents_delete_guard BEFORE DELETE ON incidents
                FOR EACH ROW EXECUTE FUNCTION incidents_delete_guard();
            CREATE TRIGGER incidents_no_truncate BEFORE TRUNCATE ON incidents
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            -- A line goes with its incident (which is gone already when the cascade comes here), or when the incident itself may go.
            CREATE OR REPLACE FUNCTION incident_events_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE i incidents;
            BEGIN
                IF TG_OP <> 'DELETE' THEN
                    RAISE EXCEPTION 'append-only table %: % refused', TG_TABLE_NAME, TG_OP USING ERRCODE = 'restrict_violation';
                END IF;
                SELECT * INTO i FROM incidents WHERE id = OLD.incident_id;
                IF FOUND THEN
                    PERFORM incident_may_go('append-only table incident_events', i);
                END IF;
                RETURN OLD;
            END;
            $$;
            DROP TRIGGER incident_events_append_only ON incident_events;
            CREATE TRIGGER incident_events_append_only BEFORE UPDATE OR DELETE ON incident_events
                FOR EACH ROW EXECUTE FUNCTION incident_events_guard();
            SQL);
        RowVersion::guard('incidents');
    }

    public function down(): void
    {
        $this->stopWhen("SELECT string_agg(number, ', ') FROM incidents WHERE complaint_id IS NOT NULL", 'an incident belongs to a complaint, and going back would forget which');
        $this->stopWhen("SELECT string_agg(DISTINCT i.number, ', ') FROM incidents i JOIN incident_events e ON e.incident_id = i.id WHERE e.to_severity IS NOT NULL", 'an incident turned out worse, and going back would forget how bad it seemed');

        RowVersion::unguard('incidents');
        DB::unprepared(<<<'SQL'
            DROP TRIGGER incident_events_append_only ON incident_events;
            CREATE TRIGGER incident_events_append_only BEFORE UPDATE OR DELETE ON incident_events
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            DROP TRIGGER incidents_no_truncate ON incidents;
            DROP TRIGGER incidents_delete_guard ON incidents;
            DROP TRIGGER incident_events_trace_check ON incident_events;
            DROP TRIGGER incidents_trace_check ON incidents;
            DROP TRIGGER incident_events_insert_guard ON incident_events;
            DROP TRIGGER incidents_guard ON incidents;
            DROP FUNCTION incident_events_guard();
            DROP FUNCTION incidents_delete_guard();
            DROP FUNCTION incident_may_go(text, incidents);
            DROP FUNCTION incidents_trace_check();
            DROP FUNCTION incident_events_insert_guard();
            DROP FUNCTION incidents_guard();
            DROP FUNCTION incident_party(incidents, uuid);
            DROP INDEX incident_events_incident_seq_index;
            DROP INDEX incidents_created_index;
            ALTER TABLE incidents DROP CONSTRAINT incidents_finding_check, DROP CONSTRAINT incidents_open_check,
                DROP COLUMN duty_shift_id, DROP COLUMN complaint_id, DROP COLUMN emergency_access_id;
            ALTER TABLE incident_events DROP COLUMN seq, DROP COLUMN from_severity, DROP COLUMN to_severity;
            DROP FUNCTION incident_severity_rank(text);
            SQL);
    }

    /** $sql answers what is in the way, or null. */
    private function stopWhen(string $sql, string $why): void
    {
        $held = DB::scalar($sql);
        if ($held !== null) {
            throw new RuntimeException("migration 024015 stops, nothing was changed: {$why} ({$held})");
        }
    }
};
