<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Doctor fees (plan-WP-11 decisions 10, 26, 30, 49).
 *
 * - doctor_fee_offers: propose, counter, accept. The rows ARE the history both sides see, so an offer is frozen: an open
 *   row takes its answer and nothing else, an answered row changes in one case only (the fee it made is withdrawn before
 *   it started). A DELETE goes through one of three doors, each a transaction-local flag that one named class sets AND a
 *   fact on the doctor's row: erasure (dorodi.doctor_erase = the doctor, erased_at set), "left" (dorodi.doctor_left = the
 *   doctor, status left), sample reset (dorodi.sample_reset = on, a sample doctor).
 *   An accepted offer names the one fee it made: same doctor, speciality, kind, mode and amount (a six-column FK), one
 *   offer per fee. A thread stays with one doctor, speciality, kind and mode. The user who made an offer never answers
 *   it; that a second admin does not answer an admin's offer is the Action's rule (made_by_side).
 * - fee_schedules_frozen_guard: a price that has started is history. Only its end may be written (once), and an end that
 *   is still ahead may be taken back. A row that has not started may be deleted. "Still ahead" is read from the database
 *   clock, a named exception to decision 59 (b).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- What an accepted offer points at. A fee never changes these columns (fee_schedules_frozen_guard).
            ALTER TABLE fee_schedules ADD CONSTRAINT fee_schedules_id_terms_unique
                UNIQUE (id, doctor_id, speciality_id, booking_kind, mode, fee_taka);

            CREATE TABLE doctor_fee_offers (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                doctor_id uuid NOT NULL,
                speciality_id uuid NOT NULL,
                booking_kind text NOT NULL DEFAULT 'scheduled',
                mode text NOT NULL,
                -- The first offer of the exchange; that one names itself.
                thread_id uuid NOT NULL,
                made_by_side text NOT NULL,
                made_by uuid NOT NULL,
                fee_taka bigint NOT NULL,
                applies_from date NULL,
                note text NULL,
                status text NOT NULL DEFAULT 'open',
                answered_by uuid NULL,
                answered_at timestamptz(6) NULL,
                answer_reason text NULL,
                -- The price an acceptance made.
                fee_schedule_id uuid NULL,
                fee_withdrawn_at timestamptz(6) NULL,
                fee_withdrawn_by uuid NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT doctor_fee_offers_doctor_id_foreign FOREIGN KEY (doctor_id) REFERENCES doctors (id) ON DELETE RESTRICT,
                CONSTRAINT doctor_fee_offers_speciality_id_foreign FOREIGN KEY (speciality_id) REFERENCES specialities (id) ON DELETE RESTRICT,
                -- NO ACTION: one DELETE takes a whole thread, first offer included.
                CONSTRAINT doctor_fee_offers_id_thread_unique UNIQUE (id, doctor_id, speciality_id, booking_kind, mode),
                CONSTRAINT doctor_fee_offers_thread_id_foreign FOREIGN KEY (thread_id, doctor_id, speciality_id, booking_kind, mode)
                    REFERENCES doctor_fee_offers (id, doctor_id, speciality_id, booking_kind, mode),
                CONSTRAINT doctor_fee_offers_made_by_foreign FOREIGN KEY (made_by) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT doctor_fee_offers_answered_by_foreign FOREIGN KEY (answered_by) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT doctor_fee_offers_fee_schedule_id_foreign FOREIGN KEY
                    (fee_schedule_id, doctor_id, speciality_id, booking_kind, mode, fee_taka)
                    REFERENCES fee_schedules (id, doctor_id, speciality_id, booking_kind, mode, fee_taka) ON DELETE RESTRICT,
                CONSTRAINT doctor_fee_offers_fee_withdrawn_by_foreign FOREIGN KEY (fee_withdrawn_by) REFERENCES users (id) ON DELETE RESTRICT,
                -- The only kind an offer covers now; more kinds are one CHECK.
                CONSTRAINT doctor_fee_offers_booking_kind_check CHECK (booking_kind = 'scheduled'),
                CONSTRAINT doctor_fee_offers_mode_check CHECK (mode IN ('video','audio')),
                CONSTRAINT doctor_fee_offers_made_by_side_check CHECK (made_by_side IN ('doctor','admin')),
                CONSTRAINT doctor_fee_offers_fee_taka_check CHECK (fee_taka > 0),
                CONSTRAINT doctor_fee_offers_status_check CHECK (status IN ('open','accepted','countered','declined','withdrawn')),
                CONSTRAINT doctor_fee_offers_answered_check CHECK (status NOT IN ('accepted','countered','declined')
                    OR (answered_by IS NOT NULL AND answered_at IS NOT NULL)),
                CONSTRAINT doctor_fee_offers_not_own_answer_check CHECK (
                    status NOT IN ('accepted','countered','declined') OR answered_by <> made_by),
                CONSTRAINT doctor_fee_offers_open_unanswered_check CHECK (
                    status <> 'open' OR num_nonnulls(answered_by, answered_at, answer_reason) = 0),
                -- An admin who declines says why; for a doctor it is optional.
                CONSTRAINT doctor_fee_offers_declined_reason_check CHECK (
                    status <> 'declined' OR answer_reason IS NOT NULL OR made_by_side = 'admin'),
                CONSTRAINT doctor_fee_offers_accepted_check CHECK (status <> 'accepted'
                    OR (applies_from IS NOT NULL AND num_nonnulls(fee_schedule_id, fee_withdrawn_at) = 1)),
                CONSTRAINT doctor_fee_offers_fee_only_accepted_check CHECK (
                    status = 'accepted' OR num_nonnulls(fee_schedule_id, fee_withdrawn_at) = 0),
                CONSTRAINT doctor_fee_offers_withdrawn_pair_check CHECK ((fee_withdrawn_at IS NULL) = (fee_withdrawn_by IS NULL)),
                CONSTRAINT doctor_fee_offers_note_check CHECK (char_length(note) <= 500),
                CONSTRAINT doctor_fee_offers_answer_reason_check CHECK (char_length(answer_reason) <= 500)
            );
            CREATE UNIQUE INDEX doctor_fee_offers_one_open_unique ON doctor_fee_offers (doctor_id) WHERE status = 'open';
            -- Q: a doctor's offers in order (also serves the doctor_id foreign key).
            CREATE INDEX doctor_fee_offers_doctor_created_index ON doctor_fee_offers (doctor_id, created_at);
            CREATE INDEX doctor_fee_offers_thread_id_index ON doctor_fee_offers (thread_id);
            -- Q: offers waiting for an answer, oldest first.
            CREATE INDEX doctor_fee_offers_open_queue_index ON doctor_fee_offers (created_at) WHERE status = 'open';
            CREATE INDEX doctor_fee_offers_speciality_id_index ON doctor_fee_offers (speciality_id);
            CREATE INDEX doctor_fee_offers_made_by_index ON doctor_fee_offers (made_by);
            CREATE INDEX doctor_fee_offers_answered_by_index ON doctor_fee_offers (answered_by);
            -- One fee, one offer (also serves the fee foreign key).
            CREATE UNIQUE INDEX doctor_fee_offers_fee_schedule_id_unique ON doctor_fee_offers (fee_schedule_id);
            CREATE INDEX doctor_fee_offers_fee_withdrawn_by_index ON doctor_fee_offers (fee_withdrawn_by);

            CREATE OR REPLACE FUNCTION doctor_fee_offers_frozen_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                owner record;
                -- What the answer to an open offer writes, and what the withdrawal of an accepted fee writes.
                answer text[] := '{status,answered_by,answered_at,answer_reason,applies_from,fee_schedule_id,updated_at}';
                withdrawal text[] := '{fee_schedule_id,fee_withdrawn_at,fee_withdrawn_by,updated_at}';
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    SELECT status, erased_at, is_sample INTO owner FROM doctors WHERE id = OLD.doctor_id;
                    IF (coalesce(current_setting('dorodi.doctor_erase', true), '') = OLD.doctor_id::text AND owner.erased_at IS NOT NULL)
                       OR (coalesce(current_setting('dorodi.doctor_left', true), '') = OLD.doctor_id::text AND owner.status = 'left')
                       OR (coalesce(current_setting('dorodi.sample_reset', true), '') = 'on' AND owner.is_sample) THEN
                        RETURN OLD;
                    END IF;
                    RAISE EXCEPTION 'fee offer % is history: DELETE refused', OLD.id USING ERRCODE = 'restrict_violation';
                END IF;

                -- An UPDATE that changes nothing is a row lock.
                IF NEW IS NOT DISTINCT FROM OLD THEN
                    RETURN NEW;
                END IF;
                IF OLD.status = 'open'
                   AND (to_jsonb(NEW) - answer) = (to_jsonb(OLD) - answer)
                   AND (OLD.applies_from IS NULL OR NEW.applies_from IS NOT DISTINCT FROM OLD.applies_from) THEN
                    RETURN NEW;
                END IF;
                IF OLD.status = 'accepted'
                   AND (to_jsonb(NEW) - withdrawal) = (to_jsonb(OLD) - withdrawal)
                   AND OLD.fee_schedule_id IS NOT NULL AND NEW.fee_schedule_id IS NULL
                   AND NEW.fee_withdrawn_at IS NOT NULL AND NEW.fee_withdrawn_by IS NOT NULL
                   -- "Withdrawn before it started" is only true while the fee is still ahead.
                   AND EXISTS (SELECT 1 FROM fee_schedules f WHERE f.id = OLD.fee_schedule_id AND f.valid_from > clock_timestamp()) THEN
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'fee offer % (%) is frozen: this UPDATE is refused', OLD.id, OLD.status
                    USING ERRCODE = 'restrict_violation';
            END;
            $$;
            CREATE TRIGGER doctor_fee_offers_frozen_guard BEFORE UPDATE OR DELETE ON doctor_fee_offers
                FOR EACH ROW EXECUTE FUNCTION doctor_fee_offers_frozen_guard();
            CREATE TRIGGER doctor_fee_offers_no_truncate BEFORE TRUNCATE ON doctor_fee_offers
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            CREATE OR REPLACE FUNCTION fee_schedules_frozen_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                movable text[] := '{valid_to,updated_at}';
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    -- A speciality fee has no doctor, so the sample door is the flag alone here.
                    IF OLD.valid_from > clock_timestamp() OR coalesce(current_setting('dorodi.sample_reset', true), '') = 'on' THEN
                        RETURN OLD;
                    END IF;
                    RAISE EXCEPTION 'fee % has started and is history: DELETE refused', OLD.id USING ERRCODE = 'restrict_violation';
                END IF;
                IF (to_jsonb(NEW) - movable) IS DISTINCT FROM (to_jsonb(OLD) - movable) THEN
                    RAISE EXCEPTION 'fee % is frozen: only its end may be written', OLD.id USING ERRCODE = 'restrict_violation';
                END IF;
                IF NEW.valid_to IS DISTINCT FROM OLD.valid_to AND OLD.valid_to IS NOT NULL
                   AND (NEW.valid_to IS NOT NULL OR OLD.valid_to <= clock_timestamp()) THEN
                    RAISE EXCEPTION 'the end of fee % is written once: it can only be taken back while it is still ahead', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER fee_schedules_frozen_guard BEFORE UPDATE OR DELETE ON fee_schedules
                FOR EACH ROW EXECUTE FUNCTION fee_schedules_frozen_guard();
            CREATE TRIGGER fee_schedules_no_truncate BEFORE TRUNCATE ON fee_schedules
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER fee_schedules_no_truncate ON fee_schedules;
            DROP TRIGGER fee_schedules_frozen_guard ON fee_schedules;
            DROP FUNCTION fee_schedules_frozen_guard();
            DROP TABLE doctor_fee_offers;
            DROP FUNCTION doctor_fee_offers_frozen_guard();
            ALTER TABLE fee_schedules DROP CONSTRAINT fee_schedules_id_terms_unique;
            SQL);
    }
};
