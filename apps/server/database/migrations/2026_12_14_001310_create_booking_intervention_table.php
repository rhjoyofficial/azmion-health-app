<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M10 booking_interventions (spec/02 section 11; FR-DPT-09, FR-PAY-11, CR-08; plan-WP-05 decisions 5 and 11,
 * review items R2 and R20): a doctor's emergency cancel, pass or reschedule, and for a pass the fee difference and
 * how the patient settles it.
 *
 * - Spec CHECKs, plus NULL-safe ones (decision 11): a pass has old_fee_taka, new_fee_taka and fee_difference_taka =
 *   new - old, and only a pass has fees; the new doctor differs from the doctor; patient_decision is pending,
 *   accepted, declined or lapsed only for a pass with a positive difference, and not_needed otherwise (a NULL
 *   decision is refused: coalesce); pending needs decision_due_at and no decided_at; a decided state needs
 *   decided_at; settlement due / wallet_and_due needs patient_due_id, paid_now / wallet_and_paid needs
 *   fee_difference_checkout_id, wallet_credit needs refund_id and a negative difference. Extra: settling a dearer
 *   pass (every settlement but wallet_credit) needs the patient's acceptance.
 * - Partial UNIQUE (booking_id) WHERE pending: one open decision per booking.
 * - Composite FKs (decision 5): (refund_id, id) -> refunds (id, cause_ref): the wallet refund of a cheaper pass
 *   names this intervention as its cause (plan-WP-04 R7; new UNIQUE (id, cause_ref) on refunds, dropped in down());
 *   (fee_difference_checkout_id, id) -> checkouts (id, purpose_id): the checkout pays this intervention.
 * - UNIQUE (id, booking_id): target of the lead's patient_dues (booking_intervention_id, booking_id) composite FK
 *   (decision 3). patient_due_id stays a plain indexed uuid: the lead adds (patient_due_id, id) -> patient_dues
 *   (id, booking_intervention_id) DEFERRABLE INITIALLY DEFERRED in 001900 (R20: the intervention is written first,
 *   then the due, then patient_due_id). notification_id: no FK by design (notifications is partitioned).
 * - booking_interventions_guard:
 *   - the doctor is the booking's doctor at insert: a no-op UPDATE of the booking row first (repo CLAUDE.md trap),
 *     so a pass of the booking in flight is waited for (READ COMMITTED: the new doctor is then read and the old one
 *     refused) or the later writer gets a serialization error (REPEATABLE READ). No FK: a pass later moves the
 *     booking to another doctor;
 *   - born pending or not_needed (R2 insert-time status; an unknown value falls through to the CHECK);
 *   - the decision moves only pending -> accepted | declined | lapsed, final after that (R2);
 *   - booking, doctor, action, reason, new doctor, new slot, fees and support task never change (otherwise the
 *     insert-time doctor rule could be dodged by an update);
 *   - settlement, fee_difference_checkout_id, refund_id, patient_due_id, new_booking_id, notification_id and
 *     decided_at are set once (NULL -> value) and never change after (money links are never re-pointed);
 *   - DELETE and TRUNCATE refused (a health record that may carry money; retention gets its own path later).
 * - The `dues.max_open_taka` limit and "decision_due_at never after the slot start" stay in the pass Action (WP-13):
 *   the database cannot read settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE refunds ADD CONSTRAINT refunds_id_cause_ref_unique UNIQUE (id, cause_ref);

            CREATE TABLE booking_interventions (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                booking_id uuid NOT NULL,
                doctor_id uuid NOT NULL,
                action text NOT NULL,
                reason text NOT NULL,
                new_doctor_id uuid NULL,
                new_slot_id uuid NULL,
                new_booking_id uuid NULL,
                old_fee_taka bigint NULL,
                new_fee_taka bigint NULL,
                fee_difference_taka bigint NULL,
                patient_decision text NULL,
                decision_due_at timestamptz(6) NULL,
                decided_at timestamptz(6) NULL,
                settlement text NULL,
                fee_difference_checkout_id uuid NULL,
                refund_id uuid NULL,
                -- Back FK to patient_dues is the lead's, 2026_12_14_001900 (decision 3, R20).
                patient_due_id uuid NULL,
                -- No FK by design: notifications is partitioned.
                notification_id uuid NULL,
                support_task_id uuid NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                -- Target of patient_dues (booking_intervention_id, booking_id) (decision 3).
                CONSTRAINT booking_interventions_id_booking_unique UNIQUE (id, booking_id),
                CONSTRAINT booking_interventions_booking_id_foreign FOREIGN KEY (booking_id) REFERENCES bookings (id) ON DELETE RESTRICT,
                CONSTRAINT booking_interventions_doctor_id_foreign FOREIGN KEY (doctor_id) REFERENCES doctors (id) ON DELETE RESTRICT,
                CONSTRAINT booking_interventions_new_doctor_id_foreign FOREIGN KEY (new_doctor_id) REFERENCES doctors (id) ON DELETE RESTRICT,
                CONSTRAINT booking_interventions_new_slot_id_foreign FOREIGN KEY (new_slot_id) REFERENCES slots (id) ON DELETE RESTRICT,
                CONSTRAINT booking_interventions_new_booking_id_foreign FOREIGN KEY (new_booking_id) REFERENCES bookings (id) ON DELETE RESTRICT,
                CONSTRAINT booking_interventions_fee_difference_checkout_foreign FOREIGN KEY (fee_difference_checkout_id, id)
                    REFERENCES checkouts (id, purpose_id) ON DELETE RESTRICT,
                CONSTRAINT booking_interventions_refund_foreign FOREIGN KEY (refund_id, id)
                    REFERENCES refunds (id, cause_ref) ON DELETE RESTRICT,
                CONSTRAINT booking_interventions_support_task_id_foreign FOREIGN KEY (support_task_id) REFERENCES support_tasks (id) ON DELETE RESTRICT,
                CONSTRAINT booking_interventions_action_check CHECK (action IN ('cancel','pass','reschedule')),
                CONSTRAINT booking_interventions_reason_check CHECK (char_length(reason) >= 5),
                CONSTRAINT booking_interventions_pass_doctor_check CHECK (action <> 'pass' OR new_doctor_id IS NOT NULL),
                CONSTRAINT booking_interventions_reschedule_slot_check CHECK (action <> 'reschedule' OR new_slot_id IS NOT NULL),
                CONSTRAINT booking_interventions_new_doctor_check CHECK (new_doctor_id IS NULL OR new_doctor_id <> doctor_id),
                CONSTRAINT booking_interventions_old_fee_taka_check CHECK (old_fee_taka >= 0),
                CONSTRAINT booking_interventions_new_fee_taka_check CHECK (new_fee_taka >= 0),
                -- NULL-safe form of spec/02's "action <> 'pass' OR fee_difference_taka IS NOT NULL" (decision 11).
                CONSTRAINT booking_interventions_fee_difference_check CHECK (action <> 'pass' OR (old_fee_taka IS NOT NULL
                    AND new_fee_taka IS NOT NULL AND fee_difference_taka IS NOT NULL AND fee_difference_taka = new_fee_taka - old_fee_taka)),
                CONSTRAINT booking_interventions_fees_pass_only_check CHECK (action = 'pass'
                    OR num_nonnulls(old_fee_taka, new_fee_taka, fee_difference_taka) = 0),
                CONSTRAINT booking_interventions_patient_decision_check CHECK (
                    patient_decision IN ('not_needed','pending','accepted','declined','lapsed')),
                -- A dearer pass waits for the patient (FR-PAY-11); everything else needs no decision. coalesce: a NULL
                -- decision is refused, not let through as unknown.
                CONSTRAINT booking_interventions_patient_decision_kind_check CHECK (
                    (action = 'pass' AND coalesce(fee_difference_taka, 0) > 0
                        AND coalesce(patient_decision, '') IN ('pending','accepted','declined','lapsed'))
                    OR (NOT (action = 'pass' AND coalesce(fee_difference_taka, 0) > 0) AND coalesce(patient_decision, '') = 'not_needed')),
                CONSTRAINT booking_interventions_pending_check CHECK (patient_decision <> 'pending'
                    OR (decision_due_at IS NOT NULL AND decided_at IS NULL)),
                CONSTRAINT booking_interventions_decided_check CHECK (patient_decision NOT IN ('accepted','declined','lapsed')
                    OR decided_at IS NOT NULL),
                CONSTRAINT booking_interventions_settlement_check CHECK (
                    settlement IN ('wallet','paid_now','due','wallet_and_paid','wallet_and_due','wallet_credit')),
                CONSTRAINT booking_interventions_settlement_due_check CHECK (settlement NOT IN ('due','wallet_and_due')
                    OR patient_due_id IS NOT NULL),
                CONSTRAINT booking_interventions_settlement_paid_check CHECK (settlement NOT IN ('paid_now','wallet_and_paid')
                    OR fee_difference_checkout_id IS NOT NULL),
                CONSTRAINT booking_interventions_settlement_wallet_credit_check CHECK (settlement <> 'wallet_credit'
                    OR (refund_id IS NOT NULL AND fee_difference_taka IS NOT NULL AND fee_difference_taka < 0)),
                CONSTRAINT booking_interventions_settlement_accepted_check CHECK (
                    settlement NOT IN ('wallet','paid_now','due','wallet_and_paid','wallet_and_due') OR patient_decision = 'accepted')
            );
            -- Q: a booking's interventions (also serves the booking_id foreign key).
            CREATE INDEX booking_interventions_booking_id_index ON booking_interventions (booking_id);
            -- Q: lapse job.
            CREATE INDEX booking_interventions_lapse_index ON booking_interventions (patient_decision, decision_due_at)
                WHERE patient_decision = 'pending';
            -- One open decision per booking (decision 11).
            CREATE UNIQUE INDEX booking_interventions_one_pending_unique ON booking_interventions (booking_id)
                WHERE patient_decision = 'pending';
            CREATE INDEX booking_interventions_doctor_id_index ON booking_interventions (doctor_id);
            CREATE INDEX booking_interventions_new_doctor_id_index ON booking_interventions (new_doctor_id) WHERE new_doctor_id IS NOT NULL;
            CREATE INDEX booking_interventions_new_slot_id_index ON booking_interventions (new_slot_id) WHERE new_slot_id IS NOT NULL;
            CREATE INDEX booking_interventions_new_booking_id_index ON booking_interventions (new_booking_id) WHERE new_booking_id IS NOT NULL;
            -- Also serves the (fee_difference_checkout_id, id) composite foreign key.
            CREATE INDEX booking_interventions_fee_difference_checkout_id_index ON booking_interventions (fee_difference_checkout_id)
                WHERE fee_difference_checkout_id IS NOT NULL;
            -- Also serves the (refund_id, id) composite foreign key.
            CREATE INDEX booking_interventions_refund_id_index ON booking_interventions (refund_id) WHERE refund_id IS NOT NULL;
            -- Serves the lead's (patient_due_id, id) composite foreign key (001900).
            CREATE INDEX booking_interventions_patient_due_id_index ON booking_interventions (patient_due_id) WHERE patient_due_id IS NOT NULL;
            CREATE INDEX booking_interventions_notification_id_index ON booking_interventions (notification_id) WHERE notification_id IS NOT NULL;
            CREATE INDEX booking_interventions_support_task_id_index ON booking_interventions (support_task_id);

            CREATE OR REPLACE FUNCTION booking_interventions_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                booking_doctor uuid;
            BEGIN
                IF TG_OP = 'TRUNCATE' THEN
                    RAISE EXCEPTION 'booking_interventions: TRUNCATE refused' USING ERRCODE = 'restrict_violation';
                END IF;
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'booking intervention %: an intervention is never deleted', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;

                IF TG_OP = 'INSERT' THEN
                    -- An unknown or NULL decision falls through to the CHECKs.
                    IF NEW.patient_decision IN ('accepted','declined','lapsed') THEN
                        RAISE EXCEPTION 'booking intervention %: it is created pending or not_needed, not %', NEW.id, NEW.patient_decision
                            USING ERRCODE = 'check_violation';
                    END IF;
                    -- A no-op UPDATE, not a plain read or a lock: a pass of this booking in flight is waited for, and at
                    -- REPEATABLE READ the later writer gets a serialization error (repo CLAUDE.md trap).
                    UPDATE bookings SET updated_at = updated_at WHERE id = NEW.booking_id RETURNING doctor_id INTO booking_doctor;
                    IF NOT FOUND THEN
                        RETURN NEW; -- the booking FK reports it
                    END IF;
                    IF booking_doctor IS DISTINCT FROM NEW.doctor_id THEN
                        RAISE EXCEPTION 'booking intervention %: doctor % is not the doctor of booking % (%)',
                            NEW.id, NEW.doctor_id, NEW.booking_id, coalesce(booking_doctor::text, 'no doctor yet')
                            USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;

                IF (NEW.booking_id, NEW.doctor_id, NEW.action, NEW.reason, NEW.new_doctor_id, NEW.new_slot_id,
                    NEW.old_fee_taka, NEW.new_fee_taka, NEW.fee_difference_taka, NEW.support_task_id)
                   IS DISTINCT FROM
                   (OLD.booking_id, OLD.doctor_id, OLD.action, OLD.reason, OLD.new_doctor_id, OLD.new_slot_id,
                    OLD.old_fee_taka, OLD.new_fee_taka, OLD.fee_difference_taka, OLD.support_task_id) THEN
                    RAISE EXCEPTION 'booking intervention %: booking, doctor, action, reason, new doctor, new slot, fees and support task never change', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;

                IF NEW.patient_decision IS DISTINCT FROM OLD.patient_decision
                   AND NOT (OLD.patient_decision = 'pending' AND NEW.patient_decision IN ('accepted','declined','lapsed')) THEN
                    RAISE EXCEPTION 'booking intervention %: patient decision may not move from % to %',
                        OLD.id, coalesce(OLD.patient_decision, 'NULL'), coalesce(NEW.patient_decision, 'NULL')
                        USING ERRCODE = 'check_violation';
                END IF;

                IF OLD.settlement IS NOT NULL AND NEW.settlement IS DISTINCT FROM OLD.settlement THEN
                    RAISE EXCEPTION 'booking intervention %: settlement is set once', OLD.id USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.fee_difference_checkout_id IS NOT NULL AND NEW.fee_difference_checkout_id IS DISTINCT FROM OLD.fee_difference_checkout_id THEN
                    RAISE EXCEPTION 'booking intervention %: fee_difference_checkout_id is set once', OLD.id USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.refund_id IS NOT NULL AND NEW.refund_id IS DISTINCT FROM OLD.refund_id THEN
                    RAISE EXCEPTION 'booking intervention %: refund_id is set once', OLD.id USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.patient_due_id IS NOT NULL AND NEW.patient_due_id IS DISTINCT FROM OLD.patient_due_id THEN
                    RAISE EXCEPTION 'booking intervention %: patient_due_id is set once', OLD.id USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.new_booking_id IS NOT NULL AND NEW.new_booking_id IS DISTINCT FROM OLD.new_booking_id THEN
                    RAISE EXCEPTION 'booking intervention %: new_booking_id is set once', OLD.id USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.notification_id IS NOT NULL AND NEW.notification_id IS DISTINCT FROM OLD.notification_id THEN
                    RAISE EXCEPTION 'booking intervention %: notification_id is set once', OLD.id USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.decided_at IS NOT NULL AND NEW.decided_at IS DISTINCT FROM OLD.decided_at THEN
                    RAISE EXCEPTION 'booking intervention %: decided_at is set once', OLD.id USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER booking_interventions_guard BEFORE INSERT OR UPDATE OR DELETE ON booking_interventions
                FOR EACH ROW EXECUTE FUNCTION booking_interventions_guard();
            CREATE TRIGGER booking_interventions_no_truncate BEFORE TRUNCATE ON booking_interventions
                FOR EACH STATEMENT EXECUTE FUNCTION booking_interventions_guard();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS booking_interventions;
            DROP FUNCTION IF EXISTS booking_interventions_guard();
            ALTER TABLE IF EXISTS refunds DROP CONSTRAINT IF EXISTS refunds_id_cause_ref_unique;
            SQL);
    }
};
