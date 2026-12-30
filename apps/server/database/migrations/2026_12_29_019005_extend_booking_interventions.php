<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M10, the doctor cannot come (plan-WP-19 decisions 12 to 19).
 *
 * - booking_interventions: who acted (the doctor, or the supervisor or the office for them), the key of the tap, so that a second tap or a
 *   lost answer is one action, and the time before and after. All frozen like the rest of what was done. A cancel has no new time, a pass
 *   keeps the time (RT-26), another time is another one.
 * - booking_interventions_guard has one door (plan-WP-11 decision 49): the reset of the sample data may delete the rows of a SAMPLE PERSON.
 * - and one for the deletion of a person (dorodi.person_erase = this person, set by Interventions only): the typed reason becomes
 *   '(erased text)', and nothing else in the row changes with it.
 * - slots_open_at_index: who is free at exactly this time in this speciality. slots_open_index begins with the doctor, so without this one
 *   the picker reads the open times of every doctor.
 * - booking_interventions_doctor_created_index: how often a doctor acted in 30 days. It takes the place of the plain one.
 */
return new class extends Migration
{
    public function up(): void
    {
        $ids = DB::table('booking_interventions')->orderBy('id')->pluck('id')->all();
        if ($ids !== []) {
            throw new RuntimeException('2026_12_29_019005 stops: nobody can say who acted in '.count($ids).' row(s) of booking_interventions: '.implode(', ', $ids));
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE booking_interventions
                ADD COLUMN acted_by_user_id uuid NOT NULL,
                ADD COLUMN once_key text NOT NULL,
                ADD COLUMN old_start timestamptz(6) NOT NULL,
                ADD COLUMN new_start timestamptz(6) NULL,
                ADD CONSTRAINT booking_interventions_acted_by_user_id_foreign FOREIGN KEY (acted_by_user_id) REFERENCES users (id) ON DELETE RESTRICT,
                ADD CONSTRAINT booking_interventions_once_unique UNIQUE (acted_by_user_id, once_key),
                ADD CONSTRAINT booking_interventions_once_key_check CHECK (char_length(once_key) BETWEEN 1 AND 100),
                -- coalesce: a missing time is a no, not an unknown.
                ADD CONSTRAINT booking_interventions_new_start_check CHECK (coalesce(CASE action
                    WHEN 'cancel' THEN new_start IS NULL
                    WHEN 'pass' THEN new_start = old_start
                    WHEN 'reschedule' THEN new_start <> old_start
                    ELSE true END, false));

            DROP INDEX booking_interventions_doctor_id_index;
            -- Q: how often did this doctor act in 30 days (also serves the doctor_id foreign key).
            CREATE INDEX booking_interventions_doctor_created_index ON booking_interventions (doctor_id, created_at DESC);
            -- Q: the doctors with a free time at exactly this moment in this speciality.
            CREATE INDEX slots_open_at_index ON slots (speciality_id, starts_at) WHERE status = 'open';
            SQL);

        $this->guard(
            ', NEW.acted_by_user_id, NEW.once_key, NEW.old_start, NEW.new_start',
            ', OLD.acted_by_user_id, OLD.once_key, OLD.old_start, OLD.new_start',
            <<<'SQL'

                                IF coalesce(current_setting('dorodi.sample_reset', true), '') = 'on'
                                   AND EXISTS (SELECT 1 FROM bookings b JOIN persons p ON p.id = b.person_id WHERE b.id = OLD.booking_id AND p.is_sample) THEN
                                    RETURN OLD;
                                END IF;
            SQL,
            <<<'SQL'

                            IF NEW.reason = '(erased text)' AND to_jsonb(NEW) - 'reason' = to_jsonb(OLD) - 'reason'
                               AND EXISTS (SELECT 1 FROM bookings b WHERE b.id = OLD.booking_id AND b.person_id::text = current_setting('dorodi.person_erase', true)) THEN
                                RETURN NEW;
                            END IF;
            SQL,
        );
    }

    public function down(): void
    {
        // Who acted, the tap and the times stand nowhere else, and with rows in the table up() could never run again.
        $ids = DB::table('booking_interventions')->orderBy('id')->pluck('id')->all();
        if ($ids !== []) {
            throw new RuntimeException('2026_12_29_019005 cannot go back: it would forget who acted in '.count($ids).' row(s) of booking_interventions: '.implode(', ', $ids));
        }

        $this->guard('', '', '', '');
        DB::unprepared(<<<'SQL'
            DROP INDEX slots_open_at_index, booking_interventions_doctor_created_index;
            CREATE INDEX booking_interventions_doctor_id_index ON booking_interventions (doctor_id);
            -- The CHECKs and the keys of the columns go with them.
            ALTER TABLE booking_interventions
                DROP CONSTRAINT booking_interventions_new_start_check,
                DROP COLUMN acted_by_user_id,
                DROP COLUMN once_key,
                DROP COLUMN old_start,
                DROP COLUMN new_start;
            SQL);
    }

    /**
     * booking_interventions_guard() word for word as 2026_12_14_001310 wrote it, with more frozen columns, a door in its DELETE and one
     * for the words of the reason.
     *
     * @param  literal-string  $new
     * @param  literal-string  $old
     * @param  literal-string  $door
     * @param  literal-string  $words
     */
    private function guard(string $new, string $old, string $door, string $words): void
    {
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION booking_interventions_guard() RETURNS trigger
            LANGUAGE plpgsql AS \$\$
            DECLARE
                booking_doctor uuid;
            BEGIN
                IF TG_OP = 'TRUNCATE' THEN
                    RAISE EXCEPTION 'booking_interventions: TRUNCATE refused' USING ERRCODE = 'restrict_violation';
                END IF;
                IF TG_OP = 'DELETE' THEN{$door}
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
                END IF;{$words}

                IF (NEW.booking_id, NEW.doctor_id, NEW.action, NEW.reason, NEW.new_doctor_id, NEW.new_slot_id,
                    NEW.old_fee_taka, NEW.new_fee_taka, NEW.fee_difference_taka, NEW.support_task_id{$new})
                   IS DISTINCT FROM
                   (OLD.booking_id, OLD.doctor_id, OLD.action, OLD.reason, OLD.new_doctor_id, OLD.new_slot_id,
                    OLD.old_fee_taka, OLD.new_fee_taka, OLD.fee_difference_taka, OLD.support_task_id{$old}) THEN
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
            \$\$;
            SQL);
    }
};
