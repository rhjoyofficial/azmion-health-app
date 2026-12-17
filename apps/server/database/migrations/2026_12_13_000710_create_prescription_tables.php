<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M06 prescriptions (spec/02 section 7, FR-RX-01, 02, 05 to 08, 14, BR-13): prescriptions, prescription_versions,
 * prescription_items, prescription_tests, prescription_warnings. A signed version is a medical-legal record.
 *
 * Who belongs to whom (plan-WP-04 decision 4, review items R3, R4, R9), all composite FKs:
 * - prescriptions (consult_id, person_id) and (consult_id, doctor_id) -> consults: the consult's patient and doctor.
 *   NO ACTION, so passing the booking (and with it the consult) to another doctor after a prescription exists is
 *   refused (R4).
 * - prescriptions (current_version_id, id) -> prescription_versions (id, prescription_id), DEFERRABLE INITIALLY
 *   DEFERRED: the current version is a version of that same prescription; the two rows are written in one
 *   transaction, so the check runs at commit.
 * - prescription_versions (prescription_id, signed_by_doctor_id) -> prescriptions (id, doctor_id): only the
 *   prescription's doctor signs it (R3).
 * - prescription_warnings (item_id, version_id) -> prescription_items (id, version_id), ON DELETE CASCADE: a
 *   warning's item is in the warning's version (R9). It replaces spec/02's single item_id FK (same CASCADE).
 *
 * Signed = signed_at set (status signed or superseded, or cancelled after signing; CHECKs tie the two) (R3):
 * - prescription_versions_guard: a version is born a draft (INSERT of anything else refused), so every signature
 *   goes through the signing UPDATE. Signing sets status 'signed' and needs the version's rule set to be the active
 *   'medicine_rules' set at that moment (read FOR SHARE: a publish retires the old set by writing its row, so the
 *   lock orders the two). Once signed, the row never changes except: signed -> superseded; signed -> cancelled with
 *   cancel_reason written in that same move; pdf_file_id written once (NULL -> value). A signed row is never deleted.
 *   prescription_id and version_no never change; a cancelled draft never changes. Any version's rule set must be of
 *   kind 'medicine_rules'.
 * - prescription_children_guard on items, tests and warnings: INSERT, UPDATE and DELETE need BOTH the old and the
 *   new version to be a draft. It makes a no-op UPDATE of each version row first (repo CLAUDE.md trap), so an item
 *   written while the version is being signed waits for the signature and then sees it (READ COMMITTED), or gets a
 *   serialization error (REPEATABLE READ). A version that no longer exists is the CASCADE of deleting a draft.
 * - BEFORE TRUNCATE refused on versions, items, tests and warnings.
 * - prescriptions_guard: consult_id, person_id, doctor_id, number and qr_token never change (the QR and the PDF
 *   carry them). Not asked by the plan; without it the composite FKs would still hold, but a signed prescription's
 *   number or QR token could be rewritten.
 *
 * Partial UNIQUEs beyond spec/02: at most one 'signed' and at most one 'draft' version per prescription. An amend
 *   (WP-17) therefore supersedes the old version BEFORE it signs the new one, in one transaction.
 * CHECKs beyond spec/02 (decision 7, R3): a signature is all or nothing (signed_at, signed_by_doctor_id,
 *   signature_method, content_hash, signed_device_session_id); signed and superseded rows are signed; a draft is not;
 *   content_hash is 32 bytes; a signed row has its mode and video seconds snapshot (RT-32); version_no >= 1;
 *   follow_up_after_days > 0; mode_at_sign and paper_size lists (paper_size = setting rx.paper_size, A4 or A5).
 * prescription_items CHECKs: all spec/02 CHECKs (BMDC capitals, route, duration, timing, dose marks all or none);
 *   the minutes-need-a-kind CHECK spells out "timing_kind IS NOT NULL" (spec/02's form passes a NULL kind).
 *   The dose text written from the marks is NOT checked: spec/02 shows it as "1+0+1" in one place and "1-0-1" in
 *   another (spec conflict, reported); the save Action writes it.
 * Plain uuid, no FK: prescription_versions.ai_draft_id (ai_drafts, WP-05, decision 1),
 *   prescription_items.prior_evidence_vault_item_id (vault_items, M07: the lead adds it in 2026_12_13_001100),
 *   prescription_versions.signed_device_session_id (device sessions are pruned by retention while prescriptions are
 *   kept; same as consent_records.device_session_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE prescriptions (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                consult_id uuid NOT NULL,
                person_id uuid NOT NULL,
                doctor_id uuid NOT NULL,
                number text NOT NULL,
                status text NOT NULL,
                current_version_id uuid NULL,
                qr_token text NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT prescriptions_number_unique UNIQUE (number),
                CONSTRAINT prescriptions_qr_token_unique UNIQUE (qr_token),
                -- Target of prescription_versions (prescription_id, signed_by_doctor_id).
                CONSTRAINT prescriptions_id_doctor_unique UNIQUE (id, doctor_id),
                CONSTRAINT prescriptions_consult_id_foreign FOREIGN KEY (consult_id) REFERENCES consults (id) ON DELETE RESTRICT,
                CONSTRAINT prescriptions_person_id_foreign FOREIGN KEY (person_id) REFERENCES persons (id) ON DELETE RESTRICT,
                CONSTRAINT prescriptions_doctor_id_foreign FOREIGN KEY (doctor_id) REFERENCES doctors (id) ON DELETE RESTRICT,
                CONSTRAINT prescriptions_consult_person_foreign FOREIGN KEY (consult_id, person_id)
                    REFERENCES consults (id, person_id) ON DELETE RESTRICT,
                CONSTRAINT prescriptions_consult_doctor_foreign FOREIGN KEY (consult_id, doctor_id)
                    REFERENCES consults (id, doctor_id) ON DELETE RESTRICT,
                CONSTRAINT prescriptions_status_check CHECK (status IN ('draft','signed','amended','cancelled'))
            );
            -- Q: my prescriptions (also serves the person_id foreign key).
            CREATE INDEX prescriptions_person_created_index ON prescriptions (person_id, created_at DESC);
            -- Also serves the two (consult_id, ...) composite foreign keys.
            CREATE INDEX prescriptions_consult_id_index ON prescriptions (consult_id);
            CREATE INDEX prescriptions_doctor_id_index ON prescriptions (doctor_id);
            -- Also serves the (current_version_id, id) composite foreign key.
            CREATE INDEX prescriptions_current_version_id_index ON prescriptions (current_version_id);

            CREATE OR REPLACE FUNCTION prescriptions_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF (NEW.consult_id, NEW.person_id, NEW.doctor_id, NEW.number, NEW.qr_token)
                   IS DISTINCT FROM (OLD.consult_id, OLD.person_id, OLD.doctor_id, OLD.number, OLD.qr_token) THEN
                    RAISE EXCEPTION 'prescription %: consult, person, doctor, number and qr_token never change', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER prescriptions_guard BEFORE UPDATE OF consult_id, person_id, doctor_id, number, qr_token ON prescriptions
                FOR EACH ROW EXECUTE FUNCTION prescriptions_guard();

            CREATE TABLE prescription_versions (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                prescription_id uuid NOT NULL,
                version_no smallint NOT NULL,
                status text NOT NULL,
                diagnosis_enc text NULL,
                diagnosis_code text NULL,
                chief_complaint_enc text NULL,
                findings_enc text NULL,
                advice_bn text NULL,
                advice_en text NULL,
                follow_up_after_days smallint NULL,
                rule_set_id uuid NOT NULL,
                mode_at_sign text NULL,
                video_seconds_at_sign integer NULL,
                signed_at timestamptz(6) NULL,
                signed_by_doctor_id uuid NULL,
                signed_device_session_id uuid NULL,
                signature_method text NULL,
                content_hash bytea NULL,
                pdf_file_id uuid NULL,
                paper_size text NOT NULL,
                amend_reason text NULL,
                cancel_reason text NULL,
                -- FK ai_drafts SET NULL comes with WP-05 (decision 1).
                ai_draft_id uuid NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                -- Also serves the prescription_id foreign key and the (prescription_id, signed_by_doctor_id) one.
                CONSTRAINT prescription_versions_prescription_version_unique UNIQUE (prescription_id, version_no),
                -- Target of prescriptions (current_version_id, id).
                CONSTRAINT prescription_versions_id_prescription_unique UNIQUE (id, prescription_id),
                CONSTRAINT prescription_versions_prescription_id_foreign FOREIGN KEY (prescription_id)
                    REFERENCES prescriptions (id) ON DELETE RESTRICT,
                CONSTRAINT prescription_versions_rule_set_id_foreign FOREIGN KEY (rule_set_id) REFERENCES rule_sets (id) ON DELETE RESTRICT,
                CONSTRAINT prescription_versions_signed_by_doctor_id_foreign FOREIGN KEY (signed_by_doctor_id)
                    REFERENCES doctors (id) ON DELETE RESTRICT,
                CONSTRAINT prescription_versions_signer_foreign FOREIGN KEY (prescription_id, signed_by_doctor_id)
                    REFERENCES prescriptions (id, doctor_id) ON DELETE RESTRICT,
                CONSTRAINT prescription_versions_pdf_file_id_foreign FOREIGN KEY (pdf_file_id) REFERENCES files (id) ON DELETE RESTRICT,
                CONSTRAINT prescription_versions_version_no_check CHECK (version_no >= 1),
                CONSTRAINT prescription_versions_status_check CHECK (status IN ('draft','signed','superseded','cancelled')),
                CONSTRAINT prescription_versions_diagnosis_check CHECK (status = 'draft' OR diagnosis_enc IS NOT NULL),
                CONSTRAINT prescription_versions_follow_up_after_days_check CHECK (follow_up_after_days > 0),
                CONSTRAINT prescription_versions_mode_at_sign_check CHECK (mode_at_sign IN ('video','audio')),
                CONSTRAINT prescription_versions_video_seconds_at_sign_check CHECK (video_seconds_at_sign >= 0),
                CONSTRAINT prescription_versions_signature_method_check CHECK (signature_method IN ('session','session_plus_biometric')),
                CONSTRAINT prescription_versions_content_hash_check CHECK (octet_length(content_hash) = 32),
                CONSTRAINT prescription_versions_paper_size_check CHECK (paper_size IN ('A4','A5')),
                CONSTRAINT prescription_versions_amend_reason_check CHECK (version_no = 1 OR amend_reason IS NOT NULL),
                CONSTRAINT prescription_versions_cancel_reason_check CHECK (status <> 'cancelled' OR cancel_reason IS NOT NULL),
                -- A signature is all or nothing (decision 7).
                CONSTRAINT prescription_versions_signature_check CHECK (
                    num_nulls(signed_at, signed_by_doctor_id, signature_method, content_hash, signed_device_session_id) IN (0, 5)),
                -- Signed and superseded rows are signed; a draft is not (R3). A cancelled row may be either.
                CONSTRAINT prescription_versions_signed_status_check CHECK (status NOT IN ('signed','superseded') OR signed_at IS NOT NULL),
                CONSTRAINT prescription_versions_draft_unsigned_check CHECK (status <> 'draft' OR signed_at IS NULL),
                -- The list A rule reads the snapshot at signing, not the booked or last mode (RT-32).
                CONSTRAINT prescription_versions_sign_snapshot_check CHECK (
                    signed_at IS NULL OR (mode_at_sign IS NOT NULL AND video_seconds_at_sign IS NOT NULL))
            );
            CREATE INDEX prescription_versions_latest_index ON prescription_versions (prescription_id, version_no DESC);
            CREATE INDEX prescription_versions_rule_set_id_index ON prescription_versions (rule_set_id);
            CREATE INDEX prescription_versions_signed_by_doctor_id_index ON prescription_versions (signed_by_doctor_id);
            CREATE INDEX prescription_versions_pdf_file_id_index ON prescription_versions (pdf_file_id);
            CREATE INDEX prescription_versions_ai_draft_id_index ON prescription_versions (ai_draft_id);
            CREATE UNIQUE INDEX prescription_versions_one_signed_unique ON prescription_versions (prescription_id) WHERE status = 'signed';
            CREATE UNIQUE INDEX prescription_versions_one_draft_unique ON prescription_versions (prescription_id) WHERE status = 'draft';

            ALTER TABLE prescriptions
                ADD CONSTRAINT prescriptions_current_version_foreign FOREIGN KEY (current_version_id, id)
                    REFERENCES prescription_versions (id, prescription_id) ON DELETE RESTRICT DEFERRABLE INITIALLY DEFERRED;

            CREATE OR REPLACE FUNCTION prescription_versions_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                set_kind text;
                set_status text;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.signed_at IS NOT NULL OR OLD.status IN ('signed','superseded') THEN
                        RAISE EXCEPTION 'prescription version %: a signed version is never deleted', OLD.id
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                    RETURN OLD;
                END IF;

                IF TG_OP = 'INSERT' THEN
                    IF NEW.status <> 'draft' OR NEW.signed_at IS NOT NULL THEN
                        RAISE EXCEPTION 'prescription version %: a version is created as a draft and signed by an update', NEW.id
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                ELSIF OLD.signed_at IS NOT NULL THEN
                    -- Signed (or superseded, or cancelled after signing): only the moves spec/02 allows.
                    IF (to_jsonb(NEW) - 'status' - 'cancel_reason' - 'pdf_file_id' - 'updated_at')
                       IS DISTINCT FROM (to_jsonb(OLD) - 'status' - 'cancel_reason' - 'pdf_file_id' - 'updated_at') THEN
                        RAISE EXCEPTION 'prescription version %: a signed version is frozen', OLD.id
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                    IF NEW.status IS DISTINCT FROM OLD.status
                       AND NOT (OLD.status = 'signed' AND NEW.status IN ('superseded','cancelled')) THEN
                        RAISE EXCEPTION 'prescription version %: a signed version may only move from signed to superseded or cancelled (% to %)',
                            OLD.id, OLD.status, NEW.status USING ERRCODE = 'restrict_violation';
                    END IF;
                    IF NEW.cancel_reason IS DISTINCT FROM OLD.cancel_reason
                       AND NOT (OLD.status = 'signed' AND NEW.status = 'cancelled' AND OLD.cancel_reason IS NULL) THEN
                        RAISE EXCEPTION 'prescription version %: the cancel reason is written only with the cancel', OLD.id
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                    IF NEW.pdf_file_id IS DISTINCT FROM OLD.pdf_file_id AND OLD.pdf_file_id IS NOT NULL THEN
                        RAISE EXCEPTION 'prescription version %: the PDF of a signed version is set once', OLD.id
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                    RETURN NEW;
                ELSIF OLD.status <> 'draft' THEN
                    IF (to_jsonb(NEW) - 'updated_at') IS DISTINCT FROM (to_jsonb(OLD) - 'updated_at') THEN
                        RAISE EXCEPTION 'prescription version %: a cancelled version never changes', OLD.id
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                    RETURN NEW;
                ELSE
                    IF NEW.prescription_id IS DISTINCT FROM OLD.prescription_id OR NEW.version_no IS DISTINCT FROM OLD.version_no THEN
                        RAISE EXCEPTION 'prescription version %: prescription_id and version_no never change', OLD.id
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                    IF NEW.signed_at IS NOT NULL AND NEW.status <> 'signed' THEN
                        RAISE EXCEPTION 'prescription version %: signing makes the status signed, not %', OLD.id, NEW.status
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                END IF;

                -- A new draft, a draft whose rule set changes, or the signing update.
                IF TG_OP = 'INSERT' OR NEW.rule_set_id IS DISTINCT FROM OLD.rule_set_id OR NEW.signed_at IS NOT NULL THEN
                    SELECT kind, status INTO set_kind, set_status FROM rule_sets WHERE id = NEW.rule_set_id FOR SHARE;
                    IF NOT FOUND THEN
                        RETURN NEW; -- the foreign key reports a missing rule set
                    END IF;
                    IF set_kind <> 'medicine_rules' THEN
                        RAISE EXCEPTION 'prescription version %: rule set % is of kind %, not medicine_rules', NEW.id, NEW.rule_set_id, set_kind
                            USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.signed_at IS NOT NULL AND set_status <> 'active' THEN
                        RAISE EXCEPTION 'prescription version %: signing needs the active medicine rule set, rule set % is %',
                            NEW.id, NEW.rule_set_id, set_status USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER prescription_versions_guard BEFORE INSERT OR UPDATE OR DELETE ON prescription_versions
                FOR EACH ROW EXECUTE FUNCTION prescription_versions_guard();
            CREATE TRIGGER prescription_versions_no_truncate BEFORE TRUNCATE ON prescription_versions
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            -- Shared by items, tests and warnings: every row write needs its old and new version to be a draft.
            CREATE OR REPLACE FUNCTION prescription_children_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                ids uuid[] := '{}';
                version_ref uuid;
                version_status text;
            BEGIN
                IF TG_OP IN ('UPDATE', 'DELETE') THEN
                    ids := ids || OLD.version_id;
                END IF;
                IF TG_OP = 'INSERT' OR (TG_OP = 'UPDATE' AND NEW.version_id IS DISTINCT FROM OLD.version_id) THEN
                    ids := ids || NEW.version_id;
                END IF;

                -- A fixed order, so two moves between the same two versions cannot deadlock.
                FOR version_ref IN SELECT DISTINCT v FROM unnest(ids) AS v ORDER BY v LOOP
                    -- A no-op UPDATE, not a plain read: a signature in flight is waited for (repo CLAUDE.md trap).
                    UPDATE prescription_versions SET updated_at = updated_at WHERE id = version_ref
                        RETURNING status INTO version_status;
                    -- Not found: the version is being deleted (CASCADE from a draft) or does not exist (the FK says so).
                    IF FOUND AND version_status <> 'draft' THEN
                        RAISE EXCEPTION '%: prescription version % is %, its rows are frozen', TG_TABLE_NAME, version_ref, version_status
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                END LOOP;

                IF TG_OP = 'DELETE' THEN
                    RETURN OLD;
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TABLE prescription_items (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                version_id uuid NOT NULL,
                medicine_id uuid NULL,
                name_snapshot text NOT NULL,
                generic_snapshot text NULL,
                strength text NULL,
                dose text NOT NULL,
                route text NOT NULL,
                duration_days smallint NULL,
                instructions_bn text NULL,
                timing_kind text NULL,
                timing_minutes smallint NULL,
                dose_morning numeric(3,1) NULL,
                dose_noon numeric(3,1) NULL,
                dose_night numeric(3,1) NULL,
                list_tag_snapshot text NOT NULL,
                -- FK vault_items RESTRICT comes in 2026_12_13_001100 (M07 is another group).
                prior_evidence_vault_item_id uuid NULL,
                prior_evidence_confirmed boolean NOT NULL DEFAULT false,
                sort smallint NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                -- Target of prescription_warnings (item_id, version_id).
                CONSTRAINT prescription_items_id_version_unique UNIQUE (id, version_id),
                -- Cascade reaches drafts only: the children guard refuses deleting rows of a signed version.
                CONSTRAINT prescription_items_version_id_foreign FOREIGN KEY (version_id)
                    REFERENCES prescription_versions (id) ON DELETE CASCADE,
                CONSTRAINT prescription_items_medicine_id_foreign FOREIGN KEY (medicine_id) REFERENCES medicines (id) ON DELETE RESTRICT,
                CONSTRAINT prescription_items_name_capitals_check CHECK (name_snapshot = upper(name_snapshot)),
                CONSTRAINT prescription_items_route_check CHECK (route IN
                    ('oral','topical','inhaled','injection','eye','ear','nasal','rectal','other')),
                CONSTRAINT prescription_items_duration_days_check CHECK (duration_days > 0),
                CONSTRAINT prescription_items_timing_kind_check CHECK (timing_kind IN ('before_food','after_food','with_food','bedtime')),
                CONSTRAINT prescription_items_timing_minutes_check CHECK (timing_minutes BETWEEN 1 AND 240),
                -- "timing_kind IS NOT NULL" spelled out: spec/02's form lets minutes sit next to a NULL kind.
                CONSTRAINT prescription_items_timing_minutes_kind_check CHECK (
                    timing_minutes IS NULL OR (timing_kind IS NOT NULL AND timing_kind IN ('before_food','after_food'))),
                CONSTRAINT prescription_items_dose_morning_check CHECK (dose_morning >= 0),
                CONSTRAINT prescription_items_dose_noon_check CHECK (dose_noon >= 0),
                CONSTRAINT prescription_items_dose_night_check CHECK (dose_night >= 0),
                CONSTRAINT prescription_items_dose_marks_check CHECK (num_nulls(dose_morning, dose_noon, dose_night) IN (0, 3)),
                -- 'blocked' can never be saved.
                CONSTRAINT prescription_items_list_tag_snapshot_check CHECK (list_tag_snapshot IN ('O','A','B1','B2')),
                CONSTRAINT prescription_items_prior_evidence_check CHECK (
                    NOT prior_evidence_confirmed OR prior_evidence_vault_item_id IS NOT NULL)
            );
            -- The medicine list in print order (also serves the version_id foreign key).
            CREATE INDEX prescription_items_version_sort_index ON prescription_items (version_id, sort);
            CREATE INDEX prescription_items_medicine_id_index ON prescription_items (medicine_id);
            CREATE INDEX prescription_items_prior_evidence_vault_item_id_index ON prescription_items (prior_evidence_vault_item_id);
            CREATE TRIGGER prescription_items_signed_guard BEFORE INSERT OR UPDATE OR DELETE ON prescription_items
                FOR EACH ROW EXECUTE FUNCTION prescription_children_guard();
            CREATE TRIGGER prescription_items_no_truncate BEFORE TRUNCATE ON prescription_items
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            CREATE TABLE prescription_tests (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                version_id uuid NOT NULL,
                test_code text NULL,
                test_name text NOT NULL,
                note text NULL,
                sort smallint NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT prescription_tests_version_id_foreign FOREIGN KEY (version_id)
                    REFERENCES prescription_versions (id) ON DELETE CASCADE
            );
            -- The test list in print order (also serves the version_id foreign key).
            CREATE INDEX prescription_tests_version_sort_index ON prescription_tests (version_id, sort);
            CREATE TRIGGER prescription_tests_signed_guard BEFORE INSERT OR UPDATE OR DELETE ON prescription_tests
                FOR EACH ROW EXECUTE FUNCTION prescription_children_guard();
            CREATE TRIGGER prescription_tests_no_truncate BEFORE TRUNCATE ON prescription_tests
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            CREATE TABLE prescription_warnings (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                version_id uuid NOT NULL,
                kind text NOT NULL,
                item_id uuid NULL,
                detail text NOT NULL,
                severity text NOT NULL,
                acknowledged_by_doctor boolean NOT NULL,
                override_reason text NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT prescription_warnings_version_id_foreign FOREIGN KEY (version_id)
                    REFERENCES prescription_versions (id) ON DELETE CASCADE,
                CONSTRAINT prescription_warnings_item_version_foreign FOREIGN KEY (item_id, version_id)
                    REFERENCES prescription_items (id, version_id) ON DELETE CASCADE,
                CONSTRAINT prescription_warnings_kind_check CHECK (kind IN ('interaction','allergy','rule','dose')),
                CONSTRAINT prescription_warnings_severity_check CHECK (severity IN ('info','warning','serious')),
                CONSTRAINT prescription_warnings_override_check CHECK (severity <> 'serious' OR override_reason IS NOT NULL)
            );
            CREATE INDEX prescription_warnings_version_id_index ON prescription_warnings (version_id);
            -- Also serves the (item_id, version_id) composite foreign key.
            CREATE INDEX prescription_warnings_item_id_index ON prescription_warnings (item_id);
            CREATE TRIGGER prescription_warnings_signed_guard BEFORE INSERT OR UPDATE OR DELETE ON prescription_warnings
                FOR EACH ROW EXECUTE FUNCTION prescription_children_guard();
            CREATE TRIGGER prescription_warnings_no_truncate BEFORE TRUNCATE ON prescription_warnings
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS prescription_warnings;
            DROP TABLE IF EXISTS prescription_tests;
            DROP TABLE IF EXISTS prescription_items;
            DROP FUNCTION IF EXISTS prescription_children_guard();
            ALTER TABLE IF EXISTS prescriptions DROP CONSTRAINT IF EXISTS prescriptions_current_version_foreign;
            DROP TABLE IF EXISTS prescription_versions;
            DROP FUNCTION IF EXISTS prescription_versions_guard();
            DROP TABLE IF EXISTS prescriptions;
            DROP FUNCTION IF EXISTS prescriptions_guard();
            SQL);
    }
};
