<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M05 consults (spec/02 section 6, FR-CALL-01 to 11, RT-31): consults, consult_checklist_items.
 * - A consult is tied to its booking by composite FKs (plan-WP-04 decision 4, review item R4):
 *   (booking_id, person_id) -> bookings (id, person_id): a consult always names its booking's patient;
 *   (booking_id, doctor_id) -> bookings (id, doctor_id) ON UPDATE CASCADE, NOT deferrable: passing the booking to
 *   another doctor carries the consult along in the same statement. MATCH SIMPLE: while consults.doctor_id is NULL
 *   (an instant booking waiting, decision 5) nothing is checked or cascaded, and the assign Action (WP-12) sets it.
 * - consults_doctor_guard lets doctor_id change only while the consult is pending_payment or waiting (R4): the
 *   cascade runs this trigger too, so a pass after the call started is refused as a whole. booking_id and person_id
 *   never change (a consult belongs to its booking for good).
 * - The consult's consent record is the patient's own: (consent_record_id, person_id) -> consent_records
 *   (id, person_id). Not asked by the plan; added because a call started on another person's consent is a legal gap.
 * - New UNIQUEs on WP-03 tables (ALTER here, dropped in down()): bookings (id, person_id), bookings (id, doctor_id),
 *   consent_records (id, person_id). Two narrow uuid indexes on bookings (plan risk: WP-12 measures the booking path).
 * - UNIQUEs on consults for later composite FKs: (id, person_id) (prescriptions, vault_items in 001100) and
 *   (id, doctor_id) (prescriptions).
 * - Departures beyond spec/02, each a named CHECK: consults.doctor_id NULL only while pending_payment, waiting or
 *   cancelled (decision 5); label limited to the bookings.label list; video_seconds >= 0; a closed consult has
 *   close_kind and closed_at; an 'audio_consult' recording source records audio only (spec/08 2.7);
 *   a checklist item is either done or not applicable, never both.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE bookings
                ADD CONSTRAINT bookings_id_person_unique UNIQUE (id, person_id),
                ADD CONSTRAINT bookings_id_doctor_unique UNIQUE (id, doctor_id);
            ALTER TABLE consent_records
                ADD CONSTRAINT consent_records_id_person_unique UNIQUE (id, person_id);

            CREATE TABLE consults (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                booking_id uuid NOT NULL,
                person_id uuid NOT NULL,
                doctor_id uuid NULL,
                mode text NOT NULL,
                label text NOT NULL,
                assisted_by_user_id uuid NULL,
                duty_shift_id uuid NULL,
                consent_record_id uuid NULL,
                status text NOT NULL,
                video_seconds integer NOT NULL DEFAULT 0,
                started_at timestamptz(6) NULL,
                ended_at timestamptz(6) NULL,
                closed_at timestamptz(6) NULL,
                close_kind text NULL,
                checklist_done_at timestamptz(6) NULL,
                service_outcome text NULL,
                service_outcome_note text NULL,
                followup_window_until timestamptz(6) NULL,
                quality_summary jsonb NULL,
                recording_mode text NOT NULL,
                recording_mode_source text NOT NULL,
                ai_listening_allowed boolean NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT consults_booking_id_unique UNIQUE (booking_id),
                CONSTRAINT consults_id_person_unique UNIQUE (id, person_id),
                CONSTRAINT consults_id_doctor_unique UNIQUE (id, doctor_id),
                CONSTRAINT consults_booking_id_foreign FOREIGN KEY (booking_id) REFERENCES bookings (id) ON DELETE RESTRICT,
                CONSTRAINT consults_person_id_foreign FOREIGN KEY (person_id) REFERENCES persons (id) ON DELETE RESTRICT,
                CONSTRAINT consults_doctor_id_foreign FOREIGN KEY (doctor_id) REFERENCES doctors (id) ON DELETE RESTRICT,
                CONSTRAINT consults_booking_person_foreign FOREIGN KEY (booking_id, person_id)
                    REFERENCES bookings (id, person_id) ON DELETE RESTRICT,
                CONSTRAINT consults_booking_doctor_foreign FOREIGN KEY (booking_id, doctor_id)
                    REFERENCES bookings (id, doctor_id) ON UPDATE CASCADE ON DELETE RESTRICT,
                CONSTRAINT consults_assisted_by_user_id_foreign FOREIGN KEY (assisted_by_user_id)
                    REFERENCES users (id) ON DELETE SET NULL,
                CONSTRAINT consults_duty_shift_id_foreign FOREIGN KEY (duty_shift_id) REFERENCES duty_shifts (id) ON DELETE RESTRICT,
                CONSTRAINT consults_consent_record_id_foreign FOREIGN KEY (consent_record_id)
                    REFERENCES consent_records (id) ON DELETE RESTRICT,
                CONSTRAINT consults_consent_person_foreign FOREIGN KEY (consent_record_id, person_id)
                    REFERENCES consent_records (id, person_id) ON DELETE RESTRICT,
                CONSTRAINT consults_mode_check CHECK (mode IN ('video','audio')),
                CONSTRAINT consults_label_check CHECK (label IN ('first','follow_up','bmdc_follow_up')),
                CONSTRAINT consults_status_check CHECK (status IN
                    ('pending_payment','waiting','in_progress','interrupted','ended','closed','cancelled')),
                CONSTRAINT consults_doctor_check CHECK (doctor_id IS NOT NULL OR status IN ('pending_payment','waiting','cancelled')),
                CONSTRAINT consults_consent_check CHECK (
                    status IN ('pending_payment','waiting','cancelled') OR consent_record_id IS NOT NULL),
                CONSTRAINT consults_video_seconds_check CHECK (video_seconds >= 0),
                CONSTRAINT consults_close_kind_check CHECK (close_kind IN ('signed','no_prescription','unable_to_complete')),
                CONSTRAINT consults_checklist_check CHECK (status <> 'closed' OR checklist_done_at IS NOT NULL),
                CONSTRAINT consults_closed_check CHECK (status <> 'closed' OR (close_kind IS NOT NULL AND closed_at IS NOT NULL)),
                CONSTRAINT consults_service_outcome_check CHECK (service_outcome IN ('enough','not_enough')),
                CONSTRAINT consults_recording_mode_check CHECK (recording_mode IN ('off','audio_only','audio_video')),
                CONSTRAINT consults_recording_mode_source_check CHECK (recording_mode_source IN
                    ('rule_speciality_kind','rule_speciality','rule_kind','default','audio_consult')),
                CONSTRAINT consults_audio_consult_check CHECK (recording_mode_source <> 'audio_consult' OR recording_mode = 'audio_only'),
                CONSTRAINT consults_quality_summary_check CHECK (quality_summary IS NULL OR jsonb_typeof(quality_summary) = 'object')
            );

            -- Q: doctor's past consults, own-patient history (also serves the doctor_id foreign key).
            CREATE INDEX consults_doctor_started_index ON consults (doctor_id, started_at DESC);
            -- Q: patient's consult list (also serves the person_id foreign key).
            CREATE INDEX consults_person_started_index ON consults (person_id, started_at DESC);
            -- Q: live ops board.
            CREATE INDEX consults_live_index ON consults (status) WHERE status IN ('waiting','in_progress','interrupted');
            CREATE INDEX consults_assisted_by_user_id_index ON consults (assisted_by_user_id);
            CREATE INDEX consults_duty_shift_id_index ON consults (duty_shift_id);
            -- Also serves the (consent_record_id, person_id) composite foreign key.
            CREATE INDEX consults_consent_record_id_index ON consults (consent_record_id);

            CREATE OR REPLACE FUNCTION consults_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.booking_id IS DISTINCT FROM OLD.booking_id OR NEW.person_id IS DISTINCT FROM OLD.person_id THEN
                    RAISE EXCEPTION 'consult %: booking_id and person_id never change', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                -- Verifier round 1: statuses only move forward (spec names no machine; lead decision, plan departure 25):
                -- pending_payment -> waiting | cancelled; waiting -> in_progress | cancelled; in_progress <-> interrupted
                -- (FL-10 drop and reconnect); in_progress | interrupted -> ended; ended -> closed; closed, cancelled final.
                IF NEW.status IS DISTINCT FROM OLD.status AND NOT (
                    (OLD.status = 'pending_payment' AND NEW.status IN ('waiting','cancelled'))
                    OR (OLD.status = 'waiting' AND NEW.status IN ('in_progress','cancelled'))
                    OR (OLD.status = 'in_progress' AND NEW.status IN ('interrupted','ended'))
                    OR (OLD.status = 'interrupted' AND NEW.status IN ('in_progress','ended'))
                    OR (OLD.status = 'ended' AND NEW.status = 'closed')) THEN
                    RAISE EXCEPTION 'consult % may not move from % to %', OLD.id, OLD.status, NEW.status
                        USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.started_at IS NOT NULL AND NEW.started_at IS DISTINCT FROM OLD.started_at THEN
                    RAISE EXCEPTION 'consult %: started_at never changes once set', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;
                -- The booking cascade arrives here too, so a pass after the call started fails as a whole (R4).
                IF NEW.doctor_id IS DISTINCT FROM OLD.doctor_id
                   AND (OLD.status NOT IN ('pending_payment','waiting') OR OLD.started_at IS NOT NULL) THEN
                    RAISE EXCEPTION 'consult %: the doctor cannot change once the consult is %', OLD.id, OLD.status
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER consults_guard BEFORE UPDATE OF booking_id, person_id, doctor_id, status, started_at ON consults
                FOR EACH ROW EXECUTE FUNCTION consults_guard();

            CREATE TABLE consult_checklist_items (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                consult_id uuid NOT NULL,
                item_key text NOT NULL,
                done_at timestamptz(6) NULL,
                not_applicable boolean NOT NULL DEFAULT false,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT consult_checklist_items_consult_item_unique UNIQUE (consult_id, item_key),
                CONSTRAINT consult_checklist_items_consult_id_foreign FOREIGN KEY (consult_id)
                    REFERENCES consults (id) ON DELETE CASCADE,
                CONSTRAINT consult_checklist_items_item_key_check CHECK (item_key IN
                    ('said_name_degree','confirmed_age_identity','adult_present_for_child')),
                CONSTRAINT consult_checklist_items_done_or_na_check CHECK (NOT (not_applicable AND done_at IS NOT NULL))
            );
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS consult_checklist_items;
            DROP TABLE IF EXISTS consults;
            DROP FUNCTION IF EXISTS consults_guard();
            ALTER TABLE consent_records DROP CONSTRAINT IF EXISTS consent_records_id_person_unique;
            ALTER TABLE bookings
                DROP CONSTRAINT IF EXISTS bookings_id_doctor_unique,
                DROP CONSTRAINT IF EXISTS bookings_id_person_unique;
            SQL);
    }
};
