<?php

declare(strict_types=1);

use App\Core\Database\RowVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Writing, signing, changing and cancelling (plan-WP-17, "Database first", decisions 1, 4, 5, 7, 17, 20 to 26).
 *
 * - The number comes from the sequence `prescription_number_seq`: a sequence and not a counter row, so nobody waits for anybody.
 * - One living prescription per consult. The label of a prescription and the state of its current version say the same; that is looked
 *   at when the transaction ends.
 * - `prescription_items`: seven ways of taking (`schedule_kind`), each with one CHECK that says which fields it has. `times_total` is
 *   a field and no sum made later, so paper and phone cannot differ.
 * - Signed words in two parts with two hashes and one seal; warnings and facts are sealed text. `code` of a warning is a number of a
 *   rule, never its condition.
 * - prescription_signing_guard(): the net under the program. It locks the login, the doctor and EVERY content first and looks then
 *   (a content that becomes forbidden in the same second was missed otherwise), and it uses its own clock.
 * - `prescription_private_conflicts`: what may not go together with something the patient keeps private. Only the patient's side reads it.
 * - `consults`: a reason instead of an invented time for a checklist nobody did, and who closed it.
 *
 * The way up refuses lines without a unit and closed consults without a name; the way back refuses as soon as one prescription is there.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::unprepared(self::LINES);
        DB::unprepared(self::VERSIONS);
        DB::unprepared(self::VERSIONS_GUARD);
        DB::unprepared(self::SIGNING);
        DB::unprepared(self::LABEL);
        DB::unprepared(self::PRIVATE_AND_CLOSING);
        // A draft carries its version to the page as an ETag, and signing compares it: two changes never have the same one.
        RowVersion::guard('prescription_versions');
    }

    public function down(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        RowVersion::unguard('prescription_versions');
        DB::unprepared(self::DOWN);
        DB::unprepared(self::VERSIONS_GUARD_BEFORE);
    }

    private const string LINES = <<<'SQL'
        DO $do$
        BEGIN
            IF EXISTS (SELECT 1 FROM prescription_items) THEN
                RAISE EXCEPTION 'prescription lines without a unit exist: delete these drafts first';
            END IF;
            IF EXISTS (SELECT 1 FROM prescription_versions WHERE signed_at IS NOT NULL OR status = 'cancelled') THEN
                RAISE EXCEPTION 'signed or cancelled prescriptions exist without their signed words';
            END IF;
            IF EXISTS (SELECT 1 FROM consults WHERE status = 'closed') THEN
                RAISE EXCEPTION 'closed consults exist without the name of who closed them';
            END IF;
        END;
        $do$;

        -- 1 = Monday to 7 = Sunday, each once.
        CREATE OR REPLACE FUNCTION rx_week_days_ok(d smallint[]) RETURNS boolean LANGUAGE sql IMMUTABLE AS $$
            SELECT cardinality(d) BETWEEN 1 AND 7 AND d <@ ARRAY[1,2,3,4,5,6,7]::smallint[]
                AND cardinality(d) = (SELECT count(DISTINCT x) FROM unnest(d) x)
        $$;

        CREATE SEQUENCE prescription_number_seq AS bigint MINVALUE 1 START 1 NO CYCLE;
        -- Goes with its table: `migrate:fresh` drops tables only, and a sequence left behind stops the next start.
        ALTER SEQUENCE prescription_number_seq OWNED BY prescriptions.number;
        ALTER TABLE prescriptions ADD CONSTRAINT prescriptions_number_form_check CHECK (number ~ '^[A-Z]{2,6}-[0-9]{4}-[0-9]{6,}$');
        -- Q1: the prescription of this consult. Two windows cannot make two of them; a cancelled one does not count.
        CREATE UNIQUE INDEX prescriptions_one_live_per_consult ON prescriptions (consult_id) WHERE status <> 'cancelled';

        ALTER TABLE prescription_items
            ALTER COLUMN dose_morning TYPE numeric(5,1),
            ALTER COLUMN dose_noon TYPE numeric(5,1),
            ALTER COLUMN dose_night TYPE numeric(5,1),
            ADD COLUMN schedule_kind text NOT NULL,
            ADD COLUMN dose_unit text NOT NULL,
            ADD COLUMN dose_amount numeric(5,1) NULL,
            ADD COLUMN every_hours smallint NULL,
            ADD COLUMN step_days smallint NULL,
            ADD COLUMN week_days smallint[] NULL,
            ADD COLUMN month_day smallint NULL,
            ADD COLUMN max_per_day numeric(5,1) NULL,
            ADD COLUMN times_total smallint NULL,
            ADD COLUMN until_next_visit boolean NOT NULL DEFAULT false,
            ADD COLUMN continues_item_id uuid NULL,
            ADD COLUMN own_words_agree boolean NOT NULL DEFAULT false,
            ADD CONSTRAINT prescription_items_continues_foreign FOREIGN KEY (continues_item_id, version_id)
                REFERENCES prescription_items (id, version_id) ON DELETE SET NULL (continues_item_id),
            ADD CONSTRAINT prescription_items_continues_check CHECK (continues_item_id IS NULL OR continues_item_id <> id),
            ADD CONSTRAINT prescription_items_schedule_kind_check CHECK (
                schedule_kind IN ('marks','every_days','weekly','monthly','every_hours','as_needed','once')),
            ADD CONSTRAINT prescription_items_dose_unit_check CHECK (
                dose_unit IN ('tablet','capsule','ml','drop','puff','sachet','suppository','unit','application','ampoule')),
            -- A typed brand: Latin letters, digits and signs, no blank at the ends, no two blanks.
            ADD CONSTRAINT prescription_items_typed_name_check CHECK (medicine_id IS NOT NULL OR name_snapshot ~ '^[!-~]+( [!-~]+)*$'),
            -- A top against typing errors; it is no check of the dose.
            ADD CONSTRAINT prescription_items_top_check CHECK (
                greatest(dose_morning, dose_noon, dose_night, dose_amount, max_per_day)
                    <= CASE dose_unit WHEN 'ml' THEN 5000 WHEN 'unit' THEN 999 ELSE 99.5 END),
            -- Whole or half pieces, in every kind; capsules, puffs, drops and the like whole only.
            ADD CONSTRAINT prescription_items_steps_check CHECK (CASE
                WHEN dose_unit = 'ml' THEN true
                WHEN dose_unit IN ('tablet','sachet','suppository','unit') THEN
                    mod(coalesce(dose_morning, 0) * 2, 1) = 0 AND mod(coalesce(dose_noon, 0) * 2, 1) = 0 AND mod(coalesce(dose_night, 0) * 2, 1) = 0
                    AND mod(coalesce(dose_amount, 0) * 2, 1) = 0 AND mod(coalesce(max_per_day, 0) * 2, 1) = 0
                ELSE
                    mod(coalesce(dose_morning, 0), 1) = 0 AND mod(coalesce(dose_noon, 0), 1) = 0 AND mod(coalesce(dose_night, 0), 1) = 0
                    AND mod(coalesce(dose_amount, 0), 1) = 0 AND mod(coalesce(max_per_day, 0), 1) = 0 END),
            ADD CONSTRAINT prescription_items_shape_check CHECK (
                CASE WHEN schedule_kind IN ('marks','every_days','weekly','monthly')
                    THEN num_nonnulls(dose_morning, dose_noon, dose_night) = 3 AND dose_morning + dose_noon + dose_night > 0
                        AND num_nonnulls(dose_amount, every_hours, max_per_day) = 0
                    ELSE num_nonnulls(dose_morning, dose_noon, dose_night) = 0 AND dose_amount IS NOT NULL AND dose_amount > 0 END
                AND (schedule_kind = 'every_days') = (step_days IS NOT NULL) AND (step_days IS NULL OR step_days BETWEEN 2 AND 90)
                AND (schedule_kind = 'weekly') = (week_days IS NOT NULL) AND (week_days IS NULL OR rx_week_days_ok(week_days))
                AND (schedule_kind = 'monthly') = (month_day IS NOT NULL) AND (month_day IS NULL OR month_day BETWEEN 1 AND 28)
                AND (schedule_kind = 'as_needed') = (max_per_day IS NOT NULL) AND (max_per_day IS NULL OR max_per_day >= dose_amount)
                AND (every_hours IS NULL OR (schedule_kind IN ('every_hours','as_needed') AND every_hours BETWEEN 1 AND 72))
                AND (schedule_kind <> 'every_hours' OR every_hours IS NOT NULL)),
            ADD CONSTRAINT prescription_items_how_long_check CHECK (CASE WHEN schedule_kind = 'once'
                THEN duration_days IS NULL AND NOT until_next_visit
                ELSE (duration_days IS NOT NULL) <> until_next_visit END),
            -- Weekly in whole weeks, monthly in months of 30 days, "every N days" counted from the days.
            ADD CONSTRAINT prescription_items_times_check CHECK (CASE
                WHEN until_next_visit OR schedule_kind NOT IN ('every_days','weekly','monthly') THEN times_total IS NULL
                WHEN schedule_kind = 'weekly' THEN times_total IS NOT NULL AND duration_days % 7 = 0
                    AND times_total = cardinality(week_days) * duration_days / 7
                WHEN schedule_kind = 'monthly' THEN times_total IS NOT NULL AND duration_days % 30 = 0 AND times_total = duration_days / 30
                ELSE times_total IS NOT NULL AND times_total = (duration_days + step_days - 1) / step_days END),
            ADD CONSTRAINT prescription_items_own_words_check CHECK (instructions_bn IS NULL OR own_words_agree);
        CREATE UNIQUE INDEX prescription_items_continues_unique ON prescription_items (continues_item_id) WHERE continues_item_id IS NOT NULL;

        CREATE TABLE prescription_item_ingredients (
            item_id uuid NOT NULL,
            version_id uuid NOT NULL,
            ingredient_id uuid NOT NULL,
            PRIMARY KEY (item_id, ingredient_id),
            CONSTRAINT prescription_item_ingredients_item_foreign FOREIGN KEY (item_id, version_id)
                REFERENCES prescription_items (id, version_id) ON DELETE CASCADE,
            CONSTRAINT prescription_item_ingredients_ingredient_id_foreign FOREIGN KEY (ingredient_id) REFERENCES ingredients (id) ON DELETE RESTRICT
        );
        -- Q: "signed since (time) with this content", and the ingredient_id foreign key.
        CREATE INDEX prescription_item_ingredients_ingredient_id_index ON prescription_item_ingredients (ingredient_id);
        CREATE INDEX prescription_item_ingredients_version_id_index ON prescription_item_ingredients (version_id);
        CREATE TRIGGER prescription_item_ingredients_signed_guard BEFORE INSERT OR UPDATE OR DELETE ON prescription_item_ingredients
            FOR EACH ROW EXECUTE FUNCTION prescription_children_guard();
        CREATE TRIGGER prescription_item_ingredients_no_truncate BEFORE TRUNCATE ON prescription_item_ingredients
            FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

        ALTER TABLE prescription_warnings RENAME COLUMN detail TO detail_enc;
        ALTER TABLE prescription_warnings RENAME COLUMN override_reason TO override_reason_enc;
        ALTER TABLE prescription_warnings
            ADD COLUMN code text NOT NULL,
            DROP CONSTRAINT prescription_warnings_kind_check,
            ADD CONSTRAINT prescription_warnings_kind_check CHECK (
                kind IN ('interaction','allergy','rule','dose','duplicate','not_checked','words')),
            ADD CONSTRAINT prescription_warnings_read_check CHECK (severity = 'info' OR acknowledged_by_doctor);
        SQL;

    private const string VERSIONS = <<<'SQL'
        ALTER TABLE prescription_versions
            ADD COLUMN safety_facts_enc text NULL,
            ADD COLUMN patient_words_enc text NULL,
            ADD COLUMN record_words_enc text NULL,
            ADD COLUMN record_hash bytea NULL,
            ADD COLUMN check_number_enc text NULL,
            ADD COLUMN seal bytea NULL,
            ADD COLUMN seal_key_id text NULL,
            ADD COLUMN cancelled_at timestamptz(6) NULL,
            ADD COLUMN cancelled_by uuid NULL,
            ADD CONSTRAINT prescription_versions_cancelled_by_foreign FOREIGN KEY (cancelled_by) REFERENCES users (id) ON DELETE RESTRICT,
            -- Signed: both parts, the second hash, the seal and its key (the first hash is content_hash). A draft: none.
            ADD CONSTRAINT prescription_versions_seal_check CHECK (
                num_nonnulls(patient_words_enc, record_words_enc, record_hash, seal, seal_key_id) = CASE WHEN signed_at IS NULL THEN 0 ELSE 5 END),
            ADD CONSTRAINT prescription_versions_facts_check CHECK (signed_at IS NULL OR safety_facts_enc IS NOT NULL),
            ADD CONSTRAINT prescription_versions_check_number_check CHECK (check_number_enc IS NULL OR signed_at IS NOT NULL),
            ADD CONSTRAINT prescription_versions_seal_length_check CHECK (octet_length(seal) = 64 AND octet_length(record_hash) = 32),
            ADD CONSTRAINT prescription_versions_cancelled_check CHECK (
                num_nonnulls(cancelled_at, cancelled_by) = CASE WHEN status = 'cancelled' THEN 2 ELSE 0 END);
        CREATE INDEX prescription_versions_cancelled_by_index ON prescription_versions (cancelled_by);
        -- Q5: what this doctor signed.
        CREATE INDEX prescription_versions_signed_index ON prescription_versions (signed_by_doctor_id, signed_at DESC) WHERE signed_at IS NOT NULL;
        -- Q6: signed, but no PDF yet.
        CREATE INDEX prescription_versions_no_pdf_index ON prescription_versions (signed_at) WHERE signed_at IS NOT NULL AND pdf_file_id IS NULL;
        SQL;

    /** The guard of 2026_12_13_000710, with one more thing a signed version may take on: who cancelled it, and when. */
    private const string VERSIONS_GUARD = <<<'SQL'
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
                IF (to_jsonb(NEW) - 'status' - 'cancel_reason' - 'pdf_file_id' - 'updated_at' - 'cancelled_at' - 'cancelled_by')
                   IS DISTINCT FROM (to_jsonb(OLD) - 'status' - 'cancel_reason' - 'pdf_file_id' - 'updated_at' - 'cancelled_at' - 'cancelled_by') THEN
                    RAISE EXCEPTION 'prescription version %: a signed version is frozen', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                IF NEW.status IS DISTINCT FROM OLD.status
                   AND NOT (OLD.status = 'signed' AND NEW.status IN ('superseded','cancelled')) THEN
                    RAISE EXCEPTION 'prescription version %: a signed version may only move from signed to superseded or cancelled (% to %)',
                        OLD.id, OLD.status, NEW.status USING ERRCODE = 'restrict_violation';
                END IF;
                IF (NEW.cancel_reason, NEW.cancelled_at, NEW.cancelled_by) IS DISTINCT FROM (OLD.cancel_reason, OLD.cancelled_at, OLD.cancelled_by)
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
        SQL;

    private const string SIGNING = <<<'SQL'
        CREATE OR REPLACE FUNCTION prescription_signing_guard() RETURNS trigger LANGUAGE plpgsql AS $$
        DECLARE
            bad text;
            bad2 text;
            s record;
        BEGIN
            IF OLD.signed_at IS NOT NULL OR NEW.signed_at IS NULL THEN
                RETURN NEW;
            END IF;

            -- Who signs: the login still lives, the doctor may practise today in Dhaka. A change under way is waited for.
            -- The login is locked before the doctor, as everywhere.
            SELECT ds.ended_at, ds.revoked_at, ds.user_id INTO s FROM device_sessions ds WHERE ds.id = NEW.signed_device_session_id FOR SHARE;
            IF NOT FOUND OR s.ended_at IS NOT NULL OR s.revoked_at IS NOT NULL
               OR NOT EXISTS (SELECT 1 FROM doctors d WHERE d.id = NEW.signed_by_doctor_id AND d.user_id = s.user_id) THEN
                RAISE EXCEPTION 'prescription version %: the login of this doctor has ended', NEW.id USING ERRCODE = 'check_violation';
            END IF;
            IF NEW.signed_at < clock_timestamp() - interval '5 minutes' THEN
                RAISE EXCEPTION 'prescription version %: a signature is not dated back', NEW.id USING ERRCODE = 'check_violation';
            END IF;
            SELECT d.status, d.credentials_valid_until, d.erased_at INTO s FROM doctors d WHERE d.id = NEW.signed_by_doctor_id FOR SHARE;
            IF NOT FOUND OR s.status IS DISTINCT FROM 'approved' OR s.erased_at IS NOT NULL OR s.credentials_valid_until IS NULL
               OR s.credentials_valid_until < (greatest(NEW.signed_at, clock_timestamp()) AT TIME ZONE 'Asia/Dhaka')::date THEN
                RAISE EXCEPTION 'prescription version %: this doctor may not practise today', NEW.id USING ERRCODE = 'check_violation';
            END IF;
            IF NOT EXISTS (SELECT 1 FROM prescriptions p WHERE p.id = NEW.prescription_id AND p.doctor_id = NEW.signed_by_doctor_id) THEN
                RAISE EXCEPTION 'prescription version %: only the doctor of the consult signs', NEW.id USING ERRCODE = 'check_violation';
            END IF;

            -- What is cancelled stays cancelled; a consult whose money went back gets no prescription afterwards.
            SELECT c.status INTO bad FROM prescriptions p JOIN prescription_versions c ON c.id = p.current_version_id
                WHERE p.id = NEW.prescription_id AND c.id <> NEW.id FOR SHARE OF c;
            IF bad = 'cancelled' THEN
                RAISE EXCEPTION 'prescription version %: this prescription was cancelled, write a new one', NEW.id USING ERRCODE = 'check_violation';
            END IF;
            PERFORM 1 FROM prescriptions p JOIN consults c ON c.id = p.consult_id WHERE p.id = NEW.prescription_id
                AND c.status = 'closed' AND c.close_kind <> 'signed' AND (c.close_kind = 'unable_to_complete' OR c.service_outcome = 'not_enough');
            IF FOUND THEN
                RAISE EXCEPTION 'prescription version %: this consult was closed and the money goes back', NEW.id USING ERRCODE = 'check_violation';
            END IF;

            -- Every content of this version, not only the forbidden ones: a change under way is waited for, in the order of the ids.
            PERFORM 1 FROM ingredients g WHERE g.id IN (SELECT ingredient_id FROM prescription_item_ingredients WHERE version_id = NEW.id)
                ORDER BY g.id FOR SHARE;
            SELECT i.name_snapshot INTO bad FROM prescription_items i WHERE i.version_id = NEW.id
                AND NOT EXISTS (SELECT 1 FROM prescription_item_ingredients x WHERE x.item_id = i.id) LIMIT 1;
            IF FOUND THEN
                RAISE EXCEPTION 'prescription version %: % has no known content', NEW.id, bad USING ERRCODE = 'check_violation';
            END IF;
            SELECT g.name INTO bad FROM prescription_item_ingredients x JOIN ingredients g ON g.id = x.ingredient_id
                WHERE x.version_id = NEW.id AND g.never_remote ORDER BY g.name LIMIT 1;
            IF FOUND THEN
                RAISE EXCEPTION 'prescription version %: % is never written by telemedicine', NEW.id, bad USING ERRCODE = 'check_violation';
            END IF;

            -- A medicine of the list: its own name, closed contents, and exactly these contents, both ways.
            SELECT i.name_snapshot INTO bad FROM prescription_items i JOIN medicines m ON m.id = i.medicine_id WHERE i.version_id = NEW.id
                AND (m.contents_closed_at IS NULL OR i.name_snapshot <> upper(m.brand_name)
                    OR EXISTS (SELECT ingredient_id FROM medicine_ingredients WHERE medicine_id = m.id
                        EXCEPT SELECT ingredient_id FROM prescription_item_ingredients WHERE item_id = i.id)
                    OR EXISTS (SELECT ingredient_id FROM prescription_item_ingredients WHERE item_id = i.id
                        EXCEPT SELECT ingredient_id FROM medicine_ingredients WHERE medicine_id = m.id)) LIMIT 1;
            IF FOUND THEN
                RAISE EXCEPTION 'prescription version %: % does not match the medicine of the list', NEW.id, bad USING ERRCODE = 'check_violation';
            END IF;

            SELECT w.brand, w.word INTO bad, bad2 FROM prescription_items i, rx_other_content_in(i.id) w
                WHERE i.version_id = NEW.id AND i.medicine_id IS NULL LIMIT 1;
            IF FOUND THEN
                RAISE EXCEPTION 'prescription version %: % carries the name of something else, %', NEW.id, bad, bad2 USING ERRCODE = 'check_violation';
            END IF;
            SELECT i.name_snapshot INTO bad FROM prescription_items i WHERE i.version_id = NEW.id AND i.medicine_id IS NULL
                AND EXISTS (SELECT 1 FROM medicines m WHERE m.is_active AND rx_plain(m.brand_name) = rx_plain(i.name_snapshot)) LIMIT 1;
            IF FOUND THEN
                RAISE EXCEPTION 'prescription version %: % is on the list, take it from there', NEW.id, bad USING ERRCODE = 'check_violation';
            END IF;

            -- "Then": after an earlier line that has an end, with the same contents.
            SELECT i.name_snapshot INTO bad FROM prescription_items i JOIN prescription_items p ON p.id = i.continues_item_id
                WHERE i.version_id = NEW.id AND (p.sort >= i.sort OR p.duration_days IS NULL
                    OR (SELECT array_agg(ingredient_id ORDER BY ingredient_id) FROM prescription_item_ingredients WHERE item_id = i.id)
                        IS DISTINCT FROM (SELECT array_agg(ingredient_id ORDER BY ingredient_id) FROM prescription_item_ingredients WHERE item_id = p.id))
                LIMIT 1;
            IF FOUND THEN
                RAISE EXCEPTION 'prescription version %: % does not continue the line before', NEW.id, bad USING ERRCODE = 'check_violation';
            END IF;

            IF NOT EXISTS (SELECT 1 FROM prescription_items WHERE version_id = NEW.id)
               AND NOT EXISTS (SELECT 1 FROM prescription_tests WHERE version_id = NEW.id) AND NEW.advice_bn IS NULL AND NEW.advice_en IS NULL THEN
                RAISE EXCEPTION 'prescription version %: nothing to sign', NEW.id USING ERRCODE = 'check_violation';
            END IF;
            RETURN NEW;
        END;
        $$;

        -- What a typed brand names that the line does not hold: another content, another name, or a brand with other contents, also one
        -- that left the list. A word that lies inside the name of a chosen content does not count ("INSULIN GLARGINE PEN").
        CREATE OR REPLACE FUNCTION rx_other_content_in(item uuid) RETURNS TABLE (brand text, word text, content uuid)
        LANGUAGE plpgsql STABLE ROWS 1 AS $$
        DECLARE
            typed text;
        BEGIN
            SELECT i.name_snapshot INTO typed FROM prescription_items i WHERE i.id = item;
            RETURN QUERY
                SELECT typed, h.hit, h.base FROM (
                    SELECT i.name AS hit, i.id AS base FROM rx_phrases(typed) AS ph(phrase) JOIN ingredients i ON rx_plain(i.name) = ph.phrase
                    UNION ALL
                    SELECT n.name, n.ingredient_id FROM rx_phrases(typed) AS ph(phrase) JOIN ingredient_names n ON rx_plain(n.name) = ph.phrase
                    UNION ALL
                    SELECT m.brand_name, mi.ingredient_id FROM rx_phrases(typed) AS ph(phrase)
                        JOIN medicines m ON rx_plain(m.brand_name) = ph.phrase JOIN medicine_ingredients mi ON mi.medicine_id = m.id
                ) h
                WHERE NOT EXISTS (SELECT 1 FROM prescription_item_ingredients x WHERE x.item_id = item AND x.ingredient_id = h.base)
                  AND NOT EXISTS (
                    SELECT 1 FROM prescription_item_ingredients x JOIN LATERAL (
                        SELECT i.name FROM ingredients i WHERE i.id = x.ingredient_id
                        UNION ALL SELECT n.name FROM ingredient_names n WHERE n.ingredient_id = x.ingredient_id) c ON true
                    WHERE x.item_id = item AND rx_holds(c.name, h.hit));
        END;
        $$;

        -- After prescription_versions_guard: the triggers of one table fire in the order of their names.
        CREATE TRIGGER prescription_versions_signing BEFORE UPDATE OF signed_at ON prescription_versions
            FOR EACH ROW EXECUTE FUNCTION prescription_signing_guard();
        SQL;

    private const string LABEL = <<<'SQL'
        CREATE OR REPLACE FUNCTION prescription_label_guard() RETURNS trigger LANGUAGE plpgsql AS $$
        DECLARE
            pid uuid;
            p record;
            cur text;
        BEGIN
            IF TG_TABLE_NAME = 'prescriptions' THEN
                pid := NEW.id;
            ELSIF TG_OP = 'DELETE' THEN
                pid := OLD.prescription_id;
            ELSE
                pid := NEW.prescription_id;
            END IF;
            SELECT status, current_version_id INTO p FROM prescriptions WHERE id = pid;
            IF NOT FOUND THEN
                RETURN NULL;
            END IF;
            SELECT status INTO cur FROM prescription_versions WHERE id = p.current_version_id;
            IF p.status = 'cancelled' AND EXISTS (SELECT 1 FROM prescription_versions WHERE prescription_id = pid AND status = 'draft') THEN
                RAISE EXCEPTION 'prescription %: cancelled, but a change is still open', pid USING ERRCODE = 'check_violation';
            END IF;
            IF EXISTS (SELECT 1 FROM prescription_versions WHERE prescription_id = pid AND status = 'signed' AND id IS DISTINCT FROM p.current_version_id)
               OR NOT (CASE p.status
                    WHEN 'draft' THEN cur IS NULL OR cur = 'draft'
                    WHEN 'cancelled' THEN cur IS NOT DISTINCT FROM 'cancelled'
                    ELSE cur IS NOT DISTINCT FROM 'signed' END) THEN
                RAISE EXCEPTION 'prescription %: the label % and the current version (%) do not agree', pid, p.status, coalesce(cur, 'none')
                    USING ERRCODE = 'check_violation';
            END IF;
            RETURN NULL;
        END;
        $$;
        CREATE CONSTRAINT TRIGGER prescriptions_label AFTER INSERT OR UPDATE ON prescriptions
            DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION prescription_label_guard();
        CREATE CONSTRAINT TRIGGER prescription_versions_label AFTER INSERT OR UPDATE OR DELETE ON prescription_versions
            DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION prescription_label_guard();
        SQL;

    private const string PRIVATE_AND_CLOSING = <<<'SQL'
        CREATE TABLE prescription_private_conflicts (
            id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
            item_id uuid NOT NULL,
            hidden_item_id uuid NOT NULL,
            serious boolean NOT NULL,
            read_at timestamptz(6) NULL,
            read_by uuid NULL,
            shown_to_doctor_at timestamptz(6) NULL,
            created_at timestamptz(6) NOT NULL DEFAULT now(),
            updated_at timestamptz(6) NOT NULL DEFAULT now(),
            CONSTRAINT prescription_private_conflicts_unique UNIQUE (item_id, hidden_item_id),
            CONSTRAINT prescription_private_conflicts_item_id_foreign FOREIGN KEY (item_id) REFERENCES prescription_items (id) ON DELETE RESTRICT,
            CONSTRAINT prescription_private_conflicts_hidden_item_id_foreign FOREIGN KEY (hidden_item_id)
                REFERENCES prescription_items (id) ON DELETE RESTRICT,
            CONSTRAINT prescription_private_conflicts_read_by_foreign FOREIGN KEY (read_by) REFERENCES users (id) ON DELETE RESTRICT,
            CONSTRAINT prescription_private_conflicts_read_check CHECK (num_nulls(read_at, read_by) IN (0, 2))
        );
        CREATE INDEX prescription_private_conflicts_hidden_item_id_index ON prescription_private_conflicts (hidden_item_id);
        CREATE INDEX prescription_private_conflicts_read_by_index ON prescription_private_conflicts (read_by);
        -- Q9: a serious note that nobody has read.
        CREATE INDEX prescription_private_conflicts_unread_index ON prescription_private_conflicts (created_at) WHERE serious AND read_at IS NULL;

        ALTER TABLE consults
            ADD COLUMN close_reason_enc text NULL,
            ADD COLUMN closed_by uuid NULL,
            ADD COLUMN closed_for_doctor boolean NOT NULL DEFAULT false,
            ADD CONSTRAINT consults_closed_by_foreign FOREIGN KEY (closed_by) REFERENCES users (id) ON DELETE RESTRICT,
            DROP CONSTRAINT consults_checklist_check,
            ADD CONSTRAINT consults_checklist_check CHECK (status <> 'closed' OR checklist_done_at IS NOT NULL OR close_reason_enc IS NOT NULL),
            ADD CONSTRAINT consults_close_reason_check CHECK (
                status <> 'closed' OR (close_kind IS NOT NULL AND close_kind = 'signed') OR close_reason_enc IS NOT NULL),
            ADD CONSTRAINT consults_closed_by_check CHECK ((status = 'closed') = (closed_by IS NOT NULL)),
            ADD CONSTRAINT consults_for_doctor_check CHECK (NOT closed_for_doctor OR (close_kind IS NOT NULL AND close_kind = 'unable_to_complete')),
            ADD CONSTRAINT consults_unable_check CHECK (close_kind IS NULL OR close_kind <> 'unable_to_complete' OR closed_for_doctor
                OR coalesce(service_outcome, '') = 'not_enough');
        CREATE INDEX consults_closed_by_index ON consults (closed_by);
        -- Q8: ended, not closed, older than 30 minutes.
        CREATE INDEX consults_unclosed_index ON consults (ended_at) WHERE status = 'ended';
        SQL;

    private const string DOWN = <<<'SQL'
        DO $do$
        DECLARE
            n integer;
        BEGIN
            SELECT count(*) INTO n FROM prescriptions;
            IF n > 0 THEN
                RAISE EXCEPTION 'there are % prescriptions or drafts: the way back would lose their words. Delete the drafts first (artisan prescriptions:drop-drafts); with a signed one there is no way back', n;
            END IF;
            SELECT count(*) INTO n FROM consults WHERE status = 'closed';
            IF n > 0 THEN
                RAISE EXCEPTION '% consults are closed: the way back would lose who closed them and why', n;
            END IF;
        END;
        $do$;

        DROP INDEX consults_unclosed_index;
        ALTER TABLE consults
            DROP CONSTRAINT consults_closed_by_check,
            DROP CONSTRAINT consults_for_doctor_check,
            DROP CONSTRAINT consults_unable_check,
            DROP CONSTRAINT consults_close_reason_check,
            DROP CONSTRAINT consults_checklist_check,
            DROP COLUMN close_reason_enc, DROP COLUMN closed_by, DROP COLUMN closed_for_doctor,
            ADD CONSTRAINT consults_checklist_check CHECK (status <> 'closed' OR checklist_done_at IS NOT NULL);
        DROP TABLE prescription_private_conflicts;

        DROP TRIGGER prescription_versions_label ON prescription_versions;
        DROP TRIGGER prescriptions_label ON prescriptions;
        DROP FUNCTION prescription_label_guard();
        DROP TRIGGER prescription_versions_signing ON prescription_versions;
        DROP FUNCTION prescription_signing_guard();
        DROP FUNCTION rx_other_content_in(uuid);

        DROP INDEX prescription_versions_no_pdf_index, prescription_versions_signed_index;
        ALTER TABLE prescription_versions
            DROP CONSTRAINT prescription_versions_seal_check,
            DROP CONSTRAINT prescription_versions_facts_check,
            DROP CONSTRAINT prescription_versions_check_number_check,
            DROP CONSTRAINT prescription_versions_seal_length_check,
            DROP CONSTRAINT prescription_versions_cancelled_check,
            DROP COLUMN safety_facts_enc, DROP COLUMN patient_words_enc, DROP COLUMN record_words_enc, DROP COLUMN record_hash,
            DROP COLUMN check_number_enc, DROP COLUMN seal, DROP COLUMN seal_key_id, DROP COLUMN cancelled_at, DROP COLUMN cancelled_by;

        ALTER TABLE prescription_warnings
            DROP CONSTRAINT prescription_warnings_read_check,
            DROP COLUMN code,
            DROP CONSTRAINT prescription_warnings_kind_check,
            ADD CONSTRAINT prescription_warnings_kind_check CHECK (kind IN ('interaction','allergy','rule','dose'));
        ALTER TABLE prescription_warnings RENAME COLUMN detail_enc TO detail;
        ALTER TABLE prescription_warnings RENAME COLUMN override_reason_enc TO override_reason;

        DROP TABLE prescription_item_ingredients;
        DROP INDEX prescription_items_continues_unique;
        ALTER TABLE prescription_items
            DROP CONSTRAINT prescription_items_continues_foreign,
            DROP CONSTRAINT prescription_items_continues_check,
            DROP CONSTRAINT prescription_items_schedule_kind_check,
            DROP CONSTRAINT prescription_items_dose_unit_check,
            DROP CONSTRAINT prescription_items_typed_name_check,
            DROP CONSTRAINT prescription_items_top_check,
            DROP CONSTRAINT prescription_items_steps_check,
            DROP CONSTRAINT prescription_items_shape_check,
            DROP CONSTRAINT prescription_items_how_long_check,
            DROP CONSTRAINT prescription_items_times_check,
            DROP CONSTRAINT prescription_items_own_words_check,
            DROP COLUMN schedule_kind, DROP COLUMN dose_unit, DROP COLUMN dose_amount, DROP COLUMN every_hours, DROP COLUMN step_days,
            DROP COLUMN week_days, DROP COLUMN month_day, DROP COLUMN max_per_day, DROP COLUMN times_total, DROP COLUMN until_next_visit,
            DROP COLUMN continues_item_id, DROP COLUMN own_words_agree,
            ALTER COLUMN dose_morning TYPE numeric(3,1),
            ALTER COLUMN dose_noon TYPE numeric(3,1),
            ALTER COLUMN dose_night TYPE numeric(3,1);
        DROP INDEX prescriptions_one_live_per_consult;
        ALTER TABLE prescriptions DROP CONSTRAINT prescriptions_number_form_check;
        DROP SEQUENCE prescription_number_seq;
        DROP FUNCTION rx_week_days_ok(smallint[]);
        SQL;

    /** The guard as 2026_12_13_000710 wrote it, for the way back. */
    private const string VERSIONS_GUARD_BEFORE = <<<'SQL'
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
        SQL;
};
