<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M06 after signing (spec/02 section 7, FR-RX-10, 11, 13, BR-05): prescription_shares, follow_up_plans,
 * medication_reminders.
 * - Shares, follow-up plans and reminders need a signed version (plan-WP-04 review item R9): a trigger on INSERT
 *   and on a change of the pointer refuses a version (or, for reminders, an item's version) whose status is not
 *   'signed'. A superseded or cancelled version cannot be newly shared or planned from. The version row is read
 *   FOR SHARE: a cancel or supersede writes that row, so the two are ordered at every isolation level.
 * - medication_reminders.person_id is the prescription's patient (R9, same trigger).
 * - A share's consent record is the prescription patient's own (same trigger; not asked by the plan, a pharmacy
 *   share on another person's consent is a privacy gap).
 * - Plain uuid, no FK (WP-05 targets, decision 1): prescription_shares.partner_id (partners),
 *   prescription_shares.service_order_id (service_orders).
 * - FKs spec/02 omits (decision 3): prescription_shares.shared_by -> users RESTRICT, medication_reminders.paused_by
 *   -> users SET NULL. follow_up_plans.booking_id -> bookings RESTRICT.
 * - Departures beyond spec/02, each a named CHECK: a 'booked' follow-up names its booking; a reminder has at least
 *   one time.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prescription_follow_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                version_ref uuid;
                version_status text;
                patient uuid;
                consent_person uuid;
            BEGIN
                IF TG_TABLE_NAME = 'medication_reminders' THEN
                    SELECT i.version_id INTO version_ref FROM prescription_items i WHERE i.id = NEW.prescription_item_id;
                ELSE
                    version_ref := NEW.version_id;
                END IF;

                SELECT v.status, p.person_id INTO version_status, patient
                    FROM prescription_versions v JOIN prescriptions p ON p.id = v.prescription_id
                    WHERE v.id = version_ref
                    FOR SHARE OF v;
                IF NOT FOUND THEN
                    RETURN NEW; -- the foreign key reports a missing version or item
                END IF;
                IF version_status <> 'signed' THEN
                    RAISE EXCEPTION '%: prescription version % is %, only a signed version can be used', TG_TABLE_NAME, version_ref, version_status
                        USING ERRCODE = 'check_violation';
                END IF;

                -- Nested IFs: PL/pgSQL resolves every NEW.<column> of one expression, even past a false AND.
                IF TG_TABLE_NAME = 'medication_reminders' THEN
                    IF NEW.person_id IS DISTINCT FROM patient THEN
                        RAISE EXCEPTION 'medication_reminders: person % is not the patient % of the prescription', NEW.person_id, patient
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;

                IF TG_TABLE_NAME = 'prescription_shares' THEN
                    SELECT person_id INTO consent_person FROM consent_records WHERE id = NEW.consent_record_id;
                    IF FOUND AND consent_person IS DISTINCT FROM patient THEN
                        RAISE EXCEPTION 'prescription_shares: consent record % is not the patient''s own', NEW.consent_record_id
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;

                RETURN NEW;
            END;
            $$;

            CREATE TABLE prescription_shares (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                version_id uuid NOT NULL,
                -- FK partners RESTRICT comes with WP-05 (decision 1).
                partner_id uuid NOT NULL,
                consent_record_id uuid NOT NULL,
                shared_by uuid NOT NULL,
                shared_at timestamptz(6) NOT NULL,
                -- FK service_orders comes with WP-05 (decision 1).
                service_order_id uuid NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT prescription_shares_version_id_foreign FOREIGN KEY (version_id)
                    REFERENCES prescription_versions (id) ON DELETE RESTRICT,
                CONSTRAINT prescription_shares_consent_record_id_foreign FOREIGN KEY (consent_record_id)
                    REFERENCES consent_records (id) ON DELETE RESTRICT,
                CONSTRAINT prescription_shares_shared_by_foreign FOREIGN KEY (shared_by) REFERENCES users (id) ON DELETE RESTRICT
            );
            -- Q: a pharmacy's shared prescriptions (also serves the partner_id column for its later FK).
            CREATE INDEX prescription_shares_partner_shared_index ON prescription_shares (partner_id, shared_at DESC);
            CREATE INDEX prescription_shares_version_id_index ON prescription_shares (version_id);
            CREATE INDEX prescription_shares_consent_record_id_index ON prescription_shares (consent_record_id);
            CREATE INDEX prescription_shares_shared_by_index ON prescription_shares (shared_by);
            CREATE INDEX prescription_shares_service_order_id_index ON prescription_shares (service_order_id);
            CREATE TRIGGER prescription_shares_signed_guard BEFORE INSERT OR UPDATE OF version_id, consent_record_id ON prescription_shares
                FOR EACH ROW EXECUTE FUNCTION prescription_follow_guard();

            CREATE TABLE follow_up_plans (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                version_id uuid NOT NULL,
                due_on date NOT NULL,
                mode text NOT NULL,
                booking_id uuid NULL,
                status text NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT follow_up_plans_version_id_foreign FOREIGN KEY (version_id)
                    REFERENCES prescription_versions (id) ON DELETE RESTRICT,
                CONSTRAINT follow_up_plans_booking_id_foreign FOREIGN KEY (booking_id) REFERENCES bookings (id) ON DELETE RESTRICT,
                CONSTRAINT follow_up_plans_mode_check CHECK (mode IN ('video','audio','in_person')),
                CONSTRAINT follow_up_plans_status_check CHECK (status IN ('planned','booked','done','skipped')),
                CONSTRAINT follow_up_plans_booked_check CHECK (status <> 'booked' OR booking_id IS NOT NULL)
            );
            CREATE INDEX follow_up_plans_version_id_index ON follow_up_plans (version_id);
            CREATE INDEX follow_up_plans_booking_id_index ON follow_up_plans (booking_id);
            CREATE TRIGGER follow_up_plans_signed_guard BEFORE INSERT OR UPDATE OF version_id ON follow_up_plans
                FOR EACH ROW EXECUTE FUNCTION prescription_follow_guard();

            CREATE TABLE medication_reminders (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                person_id uuid NOT NULL,
                prescription_item_id uuid NOT NULL,
                times_local time[] NOT NULL,
                starts_on date NOT NULL,
                ends_on date NOT NULL,
                is_active boolean NOT NULL,
                paused_by uuid NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT medication_reminders_person_id_foreign FOREIGN KEY (person_id) REFERENCES persons (id) ON DELETE RESTRICT,
                CONSTRAINT medication_reminders_prescription_item_id_foreign FOREIGN KEY (prescription_item_id)
                    REFERENCES prescription_items (id) ON DELETE RESTRICT,
                CONSTRAINT medication_reminders_paused_by_foreign FOREIGN KEY (paused_by) REFERENCES users (id) ON DELETE SET NULL,
                CONSTRAINT medication_reminders_dates_check CHECK (ends_on >= starts_on),
                CONSTRAINT medication_reminders_times_check CHECK (cardinality(times_local) > 0)
            );
            -- Q: a person's active reminders (reminder dispatch).
            CREATE INDEX medication_reminders_person_active_index ON medication_reminders (person_id) WHERE is_active;
            -- Full index for the person_id foreign key: the partial index above skips paused reminders.
            CREATE INDEX medication_reminders_person_id_index ON medication_reminders (person_id);
            CREATE INDEX medication_reminders_prescription_item_id_index ON medication_reminders (prescription_item_id);
            CREATE INDEX medication_reminders_paused_by_index ON medication_reminders (paused_by);
            CREATE TRIGGER medication_reminders_signed_guard BEFORE INSERT OR UPDATE OF person_id, prescription_item_id ON medication_reminders
                FOR EACH ROW EXECUTE FUNCTION prescription_follow_guard();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS medication_reminders;
            DROP TABLE IF EXISTS follow_up_plans;
            DROP TABLE IF EXISTS prescription_shares;
            DROP FUNCTION IF EXISTS prescription_follow_guard();
            SQL);
    }
};
