<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M10 Doctor portal (spec/02 section 11; FR-DPT-03, 04, 06, 07, FR-AID-04, FR-AIP-06, FR-RX-12; plan-WP-05
 * decisions 5, 12, 15, 16): doctor_templates, doctor_favourites, doctor_chats, doctor_chat_messages (APPEND-ONLY),
 * consult_notes, doctor_daily_stats. booking_interventions has its own migration (001310).
 *
 * doctor_templates, doctor_favourites: spec CHECKs and UNIQUEs, CASCADE with the doctor (spec). Extra CHECKs:
 *   use_count >= 0; the favourite's timing gets the prescription_items rules (minutes 1 to 240, only with before or
 *   after food, "timing_kind IS NOT NULL" spelled out), duration > 0, and dose marks shaped "1-0-1" with half steps
 *   (CR-14: three marks, each a whole number or .5).
 *
 * doctor_chats (decision 5): composite FKs (consult_id, person_id) -> consults (id, person_id) (a report follow-up is
 *   about a consult of the same patient) and (checkout_id, id) -> checkouts (id, purpose_id) (the checkout pays this
 *   chat). UNIQUE (id, ai_chat_session_id) is the target of the AI group's ai_chat_messages (doctor_chat_id,
 *   session_id) composite FK; ai_chat_session_id itself stays a plain indexed uuid until the lead joins it (001900).
 *   Extra CHECKs (NULL-safe): assigned / answered need the doctor and assigned_at; answered needs answered_at.
 *   doctor_chats_guard (extra, RT-47): a chat with a fee is born 'awaiting_payment', a free one 'waiting' (an unknown
 *   status falls through to the CHECK); leaving 'awaiting_payment' goes only to 'waiting' (with its checkout paid or
 *   free, a plain read: a checkout never leaves paid / free for an unpaid status, so the read can only refuse
 *   wrongly, never accept wrongly) or 'expired'; nothing goes back to 'awaiting_payment'; 'closed' and 'expired' are
 *   final; person, origin, consult, fee and checkout never change.
 *
 * doctor_chat_messages: APPEND-ONLY (UPDATE, DELETE, TRUNCATE refused, core_refuse_change()); a chat with history
 *   therefore cannot be deleted (its CASCADE meets the append-only rule). sender_user_id -> users SET NULL (decision
 *   4; in practice refused like every append-only user reference: users are tombstoned, never deleted). Extra CHECK:
 *   a message has a body or a file.
 *
 * consult_notes (decision 12, the prescription-version rule): born unsigned; signing sets signed_at and
 *   signed_by_doctor_id together (CHECK) and the signer is the consult's doctor (composite FK (consult_id,
 *   signed_by_doctor_id) -> consults (id, doctor_id)); a signed row refuses every change and DELETE; TRUNCATE is
 *   always refused; consult_id and version_no never change; one unsigned version per consult (partial UNIQUE).
 *   Extra CHECK: version_no >= 1. ai_draft_id: plain indexed uuid; the lead adds the composite (ai_draft_id,
 *   consult_id) -> ai_drafts (id, consult_id) RESTRICT in 001900 (decision 3).
 *
 * doctor_daily_stats (decision 16): PK (doctor_id, day), no id, no model; every count and the earnings >= 0.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE doctor_templates (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                doctor_id uuid NOT NULL,
                kind text NOT NULL,
                name text NOT NULL,
                body jsonb NOT NULL,
                use_count integer NOT NULL DEFAULT 0,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                -- Also serves the doctor_id foreign key and the template list per doctor and kind.
                CONSTRAINT doctor_templates_doctor_kind_name_unique UNIQUE (doctor_id, kind, name),
                CONSTRAINT doctor_templates_doctor_id_foreign FOREIGN KEY (doctor_id) REFERENCES doctors (id) ON DELETE CASCADE,
                CONSTRAINT doctor_templates_kind_check CHECK (kind IN ('prescription','advice','test_set','note')),
                CONSTRAINT doctor_templates_use_count_check CHECK (use_count >= 0)
            );

            CREATE TABLE doctor_favourites (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                doctor_id uuid NOT NULL,
                medicine_id uuid NOT NULL,
                default_dose text NULL,
                default_timing_kind text NULL,
                default_timing_minutes smallint NULL,
                default_dose_marks text NULL,
                default_duration_days smallint NULL,
                default_instructions_bn text NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                -- Also serves the doctor_id foreign key.
                CONSTRAINT doctor_favourites_doctor_medicine_unique UNIQUE (doctor_id, medicine_id),
                CONSTRAINT doctor_favourites_doctor_id_foreign FOREIGN KEY (doctor_id) REFERENCES doctors (id) ON DELETE CASCADE,
                CONSTRAINT doctor_favourites_medicine_id_foreign FOREIGN KEY (medicine_id) REFERENCES medicines (id) ON DELETE RESTRICT,
                CONSTRAINT doctor_favourites_default_timing_kind_check CHECK (
                    default_timing_kind IN ('before_food','after_food','with_food','bedtime')),
                CONSTRAINT doctor_favourites_default_timing_minutes_check CHECK (default_timing_minutes BETWEEN 1 AND 240),
                CONSTRAINT doctor_favourites_default_timing_minutes_kind_check CHECK (default_timing_minutes IS NULL
                    OR (default_timing_kind IS NOT NULL AND default_timing_kind IN ('before_food','after_food'))),
                CONSTRAINT doctor_favourites_default_dose_marks_check CHECK (
                    default_dose_marks ~ '^[0-9]{1,2}(\.[05])?-[0-9]{1,2}(\.[05])?-[0-9]{1,2}(\.[05])?$'),
                CONSTRAINT doctor_favourites_default_duration_days_check CHECK (default_duration_days > 0)
            );
            CREATE INDEX doctor_favourites_medicine_id_index ON doctor_favourites (medicine_id);

            CREATE TABLE doctor_chats (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                person_id uuid NOT NULL,
                origin text NOT NULL,
                consult_id uuid NULL,
                status text NOT NULL,
                assigned_doctor_id uuid NULL,
                assigned_at timestamptz(6) NULL,
                answered_at timestamptz(6) NULL,
                sla_due_at timestamptz(6) NOT NULL,
                -- FK to ai_chat_sessions (AI group) is the lead's, 2026_12_14_001900.
                ai_chat_session_id uuid NULL,
                fee_taka bigint NOT NULL DEFAULT 0,
                checkout_id uuid NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                -- Target of ai_chat_messages (doctor_chat_id, session_id) (decision 5).
                CONSTRAINT doctor_chats_id_ai_chat_session_unique UNIQUE (id, ai_chat_session_id),
                CONSTRAINT doctor_chats_person_id_foreign FOREIGN KEY (person_id) REFERENCES persons (id) ON DELETE RESTRICT,
                CONSTRAINT doctor_chats_consult_person_foreign FOREIGN KEY (consult_id, person_id)
                    REFERENCES consults (id, person_id) ON DELETE RESTRICT,
                CONSTRAINT doctor_chats_assigned_doctor_id_foreign FOREIGN KEY (assigned_doctor_id) REFERENCES doctors (id) ON DELETE RESTRICT,
                CONSTRAINT doctor_chats_checkout_foreign FOREIGN KEY (checkout_id, id)
                    REFERENCES checkouts (id, purpose_id) ON DELETE RESTRICT,
                CONSTRAINT doctor_chats_origin_check CHECK (origin IN ('ai_helper','report_followup','critical_alert')),
                CONSTRAINT doctor_chats_report_followup_check CHECK (origin <> 'report_followup' OR consult_id IS NOT NULL),
                CONSTRAINT doctor_chats_status_check CHECK (status IN ('awaiting_payment','waiting','assigned','answered','closed','expired')),
                CONSTRAINT doctor_chats_fee_taka_check CHECK (fee_taka >= 0),
                CONSTRAINT doctor_chats_checkout_check CHECK (fee_taka = 0 OR checkout_id IS NOT NULL),
                CONSTRAINT doctor_chats_assigned_check CHECK (status NOT IN ('assigned','answered')
                    OR (assigned_doctor_id IS NOT NULL AND assigned_at IS NOT NULL)),
                CONSTRAINT doctor_chats_answered_check CHECK (status <> 'answered' OR answered_at IS NOT NULL)
            );
            -- Q: doctor-reviewed chat inbox.
            CREATE INDEX doctor_chats_inbox_index ON doctor_chats (status, sla_due_at) WHERE status IN ('waiting','assigned');
            -- Q: a doctor's own chats (also serves the assigned_doctor_id foreign key).
            CREATE INDEX doctor_chats_assigned_doctor_status_index ON doctor_chats (assigned_doctor_id, status);
            -- Q: a patient's chats (also serves the person_id foreign key).
            CREATE INDEX doctor_chats_person_index ON doctor_chats (person_id, created_at DESC);
            -- Also serves the (consult_id, person_id) composite foreign key.
            CREATE INDEX doctor_chats_consult_id_index ON doctor_chats (consult_id) WHERE consult_id IS NOT NULL;
            -- Also serves the (checkout_id, id) composite foreign key.
            CREATE INDEX doctor_chats_checkout_id_index ON doctor_chats (checkout_id) WHERE checkout_id IS NOT NULL;
            CREATE INDEX doctor_chats_ai_chat_session_id_index ON doctor_chats (ai_chat_session_id) WHERE ai_chat_session_id IS NOT NULL;

            CREATE OR REPLACE FUNCTION doctor_chats_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                born text;
                checkout_status text;
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    born := CASE WHEN NEW.fee_taka > 0 THEN 'awaiting_payment' ELSE 'waiting' END;
                    -- An unknown status falls through to doctor_chats_status_check.
                    IF NEW.status IN ('awaiting_payment','waiting','assigned','answered','closed','expired') AND NEW.status <> born THEN
                        RAISE EXCEPTION 'doctor chat %: a chat with a fee is created awaiting_payment, a free one waiting, not %', NEW.id, NEW.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;

                IF (NEW.person_id, NEW.origin, NEW.consult_id, NEW.fee_taka, NEW.checkout_id)
                   IS DISTINCT FROM (OLD.person_id, OLD.origin, OLD.consult_id, OLD.fee_taka, OLD.checkout_id) THEN
                    RAISE EXCEPTION 'doctor chat %: person, origin, consult, fee and checkout never change', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;

                IF NEW.status IS DISTINCT FROM OLD.status AND (
                    OLD.status IN ('closed','expired')
                    OR NEW.status = 'awaiting_payment'
                    OR (OLD.status = 'awaiting_payment' AND NEW.status NOT IN ('waiting','expired'))) THEN
                    RAISE EXCEPTION 'doctor chat %: status may not move from % to %', OLD.id, OLD.status, NEW.status
                        USING ERRCODE = 'check_violation';
                END IF;

                IF OLD.status = 'awaiting_payment' AND NEW.status = 'waiting' THEN
                    SELECT status INTO checkout_status FROM checkouts WHERE id = NEW.checkout_id;
                    IF checkout_status IS DISTINCT FROM 'paid' AND checkout_status IS DISTINCT FROM 'free' THEN
                        RAISE EXCEPTION 'doctor chat %: checkout % is %, not paid', OLD.id, NEW.checkout_id, coalesce(checkout_status, 'missing')
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER doctor_chats_guard BEFORE INSERT OR UPDATE ON doctor_chats
                FOR EACH ROW EXECUTE FUNCTION doctor_chats_guard();

            CREATE TABLE doctor_chat_messages (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                chat_id uuid NOT NULL,
                sender_side text NOT NULL,
                sender_user_id uuid NULL,
                doctor_name_snapshot text NULL,
                bmdc_snapshot text NULL,
                body_enc text NULL,
                file_id uuid NULL,
                sent_at timestamptz(6) NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT doctor_chat_messages_chat_id_foreign FOREIGN KEY (chat_id) REFERENCES doctor_chats (id) ON DELETE CASCADE,
                CONSTRAINT doctor_chat_messages_sender_user_id_foreign FOREIGN KEY (sender_user_id) REFERENCES users (id) ON DELETE SET NULL,
                CONSTRAINT doctor_chat_messages_file_id_foreign FOREIGN KEY (file_id) REFERENCES files (id) ON DELETE RESTRICT,
                CONSTRAINT doctor_chat_messages_sender_side_check CHECK (sender_side IN ('patient','doctor','system')),
                -- A doctor replies in own name with the BMDC number (BMDC 7.4).
                CONSTRAINT doctor_chat_messages_doctor_snapshot_check CHECK (sender_side <> 'doctor'
                    OR (doctor_name_snapshot IS NOT NULL AND bmdc_snapshot IS NOT NULL)),
                CONSTRAINT doctor_chat_messages_content_check CHECK (body_enc IS NOT NULL OR file_id IS NOT NULL)
            );
            -- Q: a chat's messages in order (also serves the chat_id foreign key).
            CREATE INDEX doctor_chat_messages_chat_sent_index ON doctor_chat_messages (chat_id, sent_at);
            CREATE INDEX doctor_chat_messages_sender_user_id_index ON doctor_chat_messages (sender_user_id) WHERE sender_user_id IS NOT NULL;
            CREATE INDEX doctor_chat_messages_file_id_index ON doctor_chat_messages (file_id) WHERE file_id IS NOT NULL;
            CREATE TRIGGER doctor_chat_messages_append_only BEFORE UPDATE OR DELETE ON doctor_chat_messages
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            CREATE TRIGGER doctor_chat_messages_no_truncate BEFORE TRUNCATE ON doctor_chat_messages
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            CREATE TABLE consult_notes (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                consult_id uuid NOT NULL,
                version_no smallint NOT NULL,
                subjective_enc text NULL,
                objective_enc text NULL,
                assessment_enc text NULL,
                plan_enc text NULL,
                signed_at timestamptz(6) NULL,
                signed_by_doctor_id uuid NULL,
                -- Composite FK (ai_draft_id, consult_id) -> ai_drafts RESTRICT is the lead's, 2026_12_14_001900.
                ai_draft_id uuid NULL,
                amend_reason text NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                -- Also serves the consult_id foreign key and the (consult_id, signed_by_doctor_id) one.
                CONSTRAINT consult_notes_consult_version_unique UNIQUE (consult_id, version_no),
                CONSTRAINT consult_notes_consult_id_foreign FOREIGN KEY (consult_id) REFERENCES consults (id) ON DELETE RESTRICT,
                CONSTRAINT consult_notes_signed_by_doctor_id_foreign FOREIGN KEY (signed_by_doctor_id) REFERENCES doctors (id) ON DELETE RESTRICT,
                CONSTRAINT consult_notes_signer_foreign FOREIGN KEY (consult_id, signed_by_doctor_id)
                    REFERENCES consults (id, doctor_id) ON DELETE RESTRICT,
                CONSTRAINT consult_notes_version_no_check CHECK (version_no >= 1),
                CONSTRAINT consult_notes_amend_reason_check CHECK (version_no = 1 OR amend_reason IS NOT NULL),
                CONSTRAINT consult_notes_signature_check CHECK (num_nulls(signed_at, signed_by_doctor_id) IN (0, 2))
            );
            CREATE UNIQUE INDEX consult_notes_one_unsigned_unique ON consult_notes (consult_id) WHERE signed_at IS NULL;
            CREATE INDEX consult_notes_signed_by_doctor_id_index ON consult_notes (signed_by_doctor_id) WHERE signed_by_doctor_id IS NOT NULL;
            CREATE INDEX consult_notes_ai_draft_id_index ON consult_notes (ai_draft_id) WHERE ai_draft_id IS NOT NULL;

            CREATE OR REPLACE FUNCTION consult_notes_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'TRUNCATE' THEN
                    RAISE EXCEPTION 'consult_notes: TRUNCATE refused (a signed note is a medical record)'
                        USING ERRCODE = 'restrict_violation';
                END IF;
                IF TG_OP = 'INSERT' THEN
                    IF NEW.signed_at IS NOT NULL OR NEW.signed_by_doctor_id IS NOT NULL THEN
                        RAISE EXCEPTION 'consult note %: a note is created unsigned and signed by an update', NEW.id
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                IF TG_OP = 'DELETE' THEN
                    IF OLD.signed_at IS NOT NULL THEN
                        RAISE EXCEPTION 'consult note %: a signed note is never deleted', OLD.id
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                    RETURN OLD;
                END IF;
                IF OLD.signed_at IS NOT NULL THEN
                    IF to_jsonb(NEW) - 'updated_at' IS DISTINCT FROM to_jsonb(OLD) - 'updated_at' THEN
                        RAISE EXCEPTION 'consult note %: a signed note never changes (an amendment is the next version)', OLD.id
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                IF NEW.consult_id IS DISTINCT FROM OLD.consult_id OR NEW.version_no IS DISTINCT FROM OLD.version_no THEN
                    RAISE EXCEPTION 'consult note %: consult_id and version_no never change', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER consult_notes_guard BEFORE INSERT OR UPDATE OR DELETE ON consult_notes
                FOR EACH ROW EXECUTE FUNCTION consult_notes_guard();
            CREATE TRIGGER consult_notes_no_truncate BEFORE TRUNCATE ON consult_notes
                FOR EACH STATEMENT EXECUTE FUNCTION consult_notes_guard();

            CREATE TABLE doctor_daily_stats (
                doctor_id uuid NOT NULL,
                day date NOT NULL,
                consults integer NOT NULL,
                avg_wait_s integer NULL,
                avg_duration_s integer NULL,
                no_shows integer NOT NULL,
                rating_count integer NOT NULL,
                rating_sum integer NOT NULL,
                earnings_taka bigint NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                -- Also serves the doctor_id foreign key and a doctor's days in order.
                CONSTRAINT doctor_daily_stats_pkey PRIMARY KEY (doctor_id, day),
                CONSTRAINT doctor_daily_stats_doctor_id_foreign FOREIGN KEY (doctor_id) REFERENCES doctors (id) ON DELETE CASCADE,
                CONSTRAINT doctor_daily_stats_consults_check CHECK (consults >= 0),
                CONSTRAINT doctor_daily_stats_avg_wait_s_check CHECK (avg_wait_s >= 0),
                CONSTRAINT doctor_daily_stats_avg_duration_s_check CHECK (avg_duration_s >= 0),
                CONSTRAINT doctor_daily_stats_no_shows_check CHECK (no_shows >= 0),
                CONSTRAINT doctor_daily_stats_rating_count_check CHECK (rating_count >= 0),
                CONSTRAINT doctor_daily_stats_rating_sum_check CHECK (rating_sum >= 0),
                CONSTRAINT doctor_daily_stats_earnings_taka_check CHECK (earnings_taka >= 0)
            );
            SQL);
    }

    public function down(): void
    {
        // Dropping a table drops its triggers; core_refuse_change() is shared and stays.
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS doctor_daily_stats;
            DROP TABLE IF EXISTS consult_notes;
            DROP FUNCTION IF EXISTS consult_notes_guard();
            DROP TABLE IF EXISTS doctor_chat_messages;
            DROP TABLE IF EXISTS doctor_chats;
            DROP FUNCTION IF EXISTS doctor_chats_guard();
            DROP TABLE IF EXISTS doctor_favourites;
            DROP TABLE IF EXISTS doctor_templates;
            SQL);
    }
};
