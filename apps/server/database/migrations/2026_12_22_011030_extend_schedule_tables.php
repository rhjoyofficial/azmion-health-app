<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M03 weekly plan, exceptions and slots (plan-WP-11 decisions 32, 33, 34).
 *
 * - schedule_templates: two blocks of one doctor never cover the same hour of the same weekday on the same day; start and
 *   end stand on 5-minute marks; a block is a whole number of consults.
 * - schedule_exceptions: who wrote it; extra hours carry their own consult length and modes, the other kinds carry none;
 *   at most 366 days; two extra-hours blocks of one doctor never overlap. Extra hours follow the rules of a weekly block:
 *   5-minute marks, a whole number of consults, at most a day.
 * - slots.release_to: what the slot becomes when its hold or booking lets go. slots_release_guard: a taken slot may only
 *   become booked or be released, and a release (a change to 'open') ends as the release_to that stood in the row before
 *   the statement says, without its old booking and hold time. So a slot outside the new hours, or of a doctor who lost
 *   bookability meanwhile, never comes back on sale, and the next patient never meets the last one's booking. A change
 *   that does not start from held or booked is not touched: the reconcile reopens a blocked slot itself. A void slot is
 *   never held or booked, and a taken slot is never deleted (slots_taken_delete_guard; the sample reset door passes).
 *   The BEFORE triggers of slots fire in name order: slots_booking_guard, slots_release_guard, slots_shift_window_guard.
 * - slots.speciality_id: the speciality the slot was made for, so a later change of the primary re-prices nothing. An old
 *   slot takes the one of its booking, else of its block, else the doctor's primary.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->stopOn(
            'SELECT DISTINCT s.doctor_id AS id FROM slots s
               LEFT JOIN bookings b ON b.id = s.booking_id
               LEFT JOIN schedule_templates t ON t.id = s.generated_from_template_id
              WHERE b.speciality_id IS NULL AND t.speciality_id IS NULL
                AND NOT EXISTS (SELECT 1 FROM doctor_specialities l WHERE l.doctor_id = s.doctor_id AND l.is_primary) ORDER BY 1',
            'a doctor has slots and no primary speciality',
        );
        $this->stopOn(
            "SELECT id FROM slots WHERE status = 'booked' AND booking_id IS NULL ORDER BY id",
            'a booked slot names no booking',
        );
        $this->stopOn(
            "SELECT id FROM slots WHERE status NOT IN ('held','booked') AND booking_id IS NOT NULL ORDER BY id",
            'a free slot still names a booking',
        );
        $this->stopOn(
            "SELECT id FROM schedule_exceptions WHERE kind = 'extra_hours' ORDER BY id",
            'an extra-hours exception has no consult length and no modes',
        );
        $this->stopOn(
            "SELECT id FROM schedule_exceptions WHERE ends_at - starts_at > interval '366 days' ORDER BY id",
            'an exception is longer than 366 days',
        );
        $this->stopOn(
            'SELECT id FROM schedule_templates
              WHERE mod(extract(epoch FROM start_time), 300) <> 0 OR mod(extract(epoch FROM end_time), 300) <> 0 ORDER BY id',
            'a working block does not start and end on a 5-minute mark',
        );
        $this->stopOn(
            'SELECT id FROM schedule_templates WHERE mod(extract(epoch FROM (end_time - start_time)), slot_minutes * 60) <> 0 ORDER BY id',
            'a working block is not a whole number of consults',
        );
        $this->stopOn(
            "SELECT DISTINCT a.doctor_id AS id FROM schedule_templates a
               JOIN schedule_templates b ON b.doctor_id = a.doctor_id AND b.weekday = a.weekday AND b.id <> a.id
                AND a.start_time < b.end_time AND b.start_time < a.end_time
                AND daterange(a.valid_from, a.valid_to, '[]') && daterange(b.valid_from, b.valid_to, '[]')
              ORDER BY 1",
            'a doctor has two working blocks over the same hour',
        );

        Schema::table('schedule_exceptions', function (Blueprint $table): void {
            $table->foreignUuid('created_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $table->smallInteger('slot_minutes')->nullable();
            $table->rawColumn('modes', 'text[]')->nullable();
            $table->foreignUuid('speciality_id')->nullable()->index()->constrained('specialities')->restrictOnDelete();
        });
        Schema::table('slots', function (Blueprint $table): void {
            $table->text('release_to')->default('open');
            // Its foreign key and index come after the backfill, so the backfill does not feed the index row by row.
            $table->uuid('speciality_id')->nullable();
        });

        DB::unprepared(<<<'SQL'
            UPDATE schedule_exceptions e SET created_by = d.user_id FROM doctors d WHERE d.id = e.doctor_id;
            UPDATE slots s SET speciality_id = coalesce(b.speciality_id, t.speciality_id, l.speciality_id)
              FROM slots old
              LEFT JOIN bookings b ON b.id = old.booking_id
              LEFT JOIN schedule_templates t ON t.id = old.generated_from_template_id
              LEFT JOIN doctor_specialities l ON l.doctor_id = old.doctor_id AND l.is_primary
             WHERE old.id = s.id;
            ALTER TABLE schedule_exceptions ALTER COLUMN created_by SET NOT NULL;
            ALTER TABLE slots
                ALTER COLUMN speciality_id SET NOT NULL,
                ADD CONSTRAINT slots_speciality_id_foreign FOREIGN KEY (speciality_id) REFERENCES specialities (id) ON DELETE RESTRICT;
            CREATE INDEX slots_speciality_id_index ON slots (speciality_id);

            ALTER TABLE schedule_templates
                ADD CONSTRAINT schedule_templates_times_mark_check CHECK (
                    mod(extract(epoch FROM start_time), 300) = 0 AND mod(extract(epoch FROM end_time), 300) = 0),
                ADD CONSTRAINT schedule_templates_whole_slots_check CHECK (
                    mod(extract(epoch FROM (end_time - start_time)), slot_minutes * 60) = 0),
                -- Minutes of the day as integers: PostgreSQL has no range type over time.
                ADD CONSTRAINT schedule_templates_no_overlap EXCLUDE USING gist (
                    doctor_id WITH =,
                    weekday WITH =,
                    int4range((extract(epoch FROM start_time) / 60)::int, (extract(epoch FROM end_time) / 60)::int) WITH &&,
                    daterange(valid_from, valid_to, '[]') WITH &&
                );

            ALTER TABLE schedule_exceptions
                ADD CONSTRAINT schedule_exceptions_extra_hours_check CHECK (
                    CASE WHEN kind = 'extra_hours'
                         THEN slot_minutes IS NOT NULL AND modes IS NOT NULL
                         ELSE num_nonnulls(slot_minutes, modes, speciality_id) = 0 END),
                ADD CONSTRAINT schedule_exceptions_slot_minutes_check CHECK (slot_minutes BETWEEN 5 AND 120),
                -- Video, audio or both, each once.
                ADD CONSTRAINT schedule_exceptions_modes_check CHECK (
                    cardinality(modes) > 0 AND modes <@ ARRAY['video','audio']::text[]
                    AND cardinality(modes) = (modes @> ARRAY['video']::text[])::int + (modes @> ARRAY['audio']::text[])::int),
                ADD CONSTRAINT schedule_exceptions_length_check CHECK (
                    ends_at - starts_at <= CASE WHEN kind = 'extra_hours' THEN interval '24 hours' ELSE interval '366 days' END),
                ADD CONSTRAINT schedule_exceptions_times_mark_check CHECK (kind <> 'extra_hours' OR (
                    date_bin('5 minutes', starts_at, timestamptz '2000-01-01 00:00:00+00') = starts_at
                    AND date_bin('5 minutes', ends_at, timestamptz '2000-01-01 00:00:00+00') = ends_at)),
                -- The name sorts after slot_minutes_check, which refuses a length of 0 before this one divides by it.
                ADD CONSTRAINT schedule_exceptions_whole_slots_check CHECK (
                    mod(extract(epoch FROM (ends_at - starts_at)), slot_minutes * 60) = 0),
                ADD CONSTRAINT schedule_exceptions_extra_no_overlap EXCLUDE USING gist (
                    doctor_id WITH =, tstzrange(starts_at, ends_at) WITH &&) WHERE (kind = 'extra_hours');
            -- Q: the exceptions of a doctor that have not ended.
            CREATE INDEX schedule_exceptions_doctor_ends_index ON schedule_exceptions (doctor_id, ends_at);

            ALTER TABLE slots
                ADD CONSTRAINT slots_release_to_check CHECK (release_to IN ('open','blocked','void')),
                ADD CONSTRAINT slots_booked_check CHECK (status <> 'booked' OR booking_id IS NOT NULL),
                ADD CONSTRAINT slots_free_no_booking_check CHECK (status IN ('held','booked') OR booking_id IS NULL);
            -- Q: the times patients hold: the kept list, the clash list, the doctor's day.
            CREATE INDEX slots_taken_index ON slots (doctor_id, starts_at) WHERE status IN ('held','booked');
            -- Q: the prune of old free slots.
            CREATE INDEX slots_prune_index ON slots (ends_at) WHERE status IN ('open','blocked','void');

            CREATE OR REPLACE FUNCTION slots_release_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                -- A withdrawn time comes back through the reconcile (void to open), never straight to a patient.
                IF OLD.status = 'void' AND NEW.status IN ('held','booked') THEN
                    RAISE EXCEPTION 'slot % is void: it cannot be %', OLD.id, NEW.status USING ERRCODE = 'check_violation';
                END IF;
                -- The reconcile names status for every row it visits: a row whose status stays is let through.
                IF OLD.status NOT IN ('held','booked') OR NEW.status IS NOT DISTINCT FROM OLD.status THEN
                    RETURN NEW;
                END IF;
                IF NEW.status = 'open' THEN
                    -- The mark that stood there: a release that writes a new mark does not choose its own end.
                    NEW.status := OLD.release_to;
                    NEW.booking_id := NULL;
                    NEW.hold_expires_at := NULL;
                ELSIF NEW.status <> 'booked' THEN
                    RAISE EXCEPTION 'slot % is %: it can be booked or released, not set to %', OLD.id, OLD.status, NEW.status
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER slots_release_guard BEFORE UPDATE OF status ON slots
                FOR EACH ROW EXECUTE FUNCTION slots_release_guard();

            CREATE OR REPLACE FUNCTION slots_taken_delete_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF coalesce(current_setting('dorodi.sample_reset', true), '') = 'on'
                   AND EXISTS (SELECT 1 FROM doctors WHERE id = OLD.doctor_id AND is_sample) THEN
                    RETURN OLD;
                END IF;
                RAISE EXCEPTION 'slot % is %: DELETE refused, release it first', OLD.id, OLD.status
                    USING ERRCODE = 'restrict_violation';
            END;
            $$;
            CREATE TRIGGER slots_taken_delete_guard BEFORE DELETE ON slots
                FOR EACH ROW WHEN (OLD.status IN ('held','booked')) EXECUTE FUNCTION slots_taken_delete_guard();
            SQL);
    }

    public function down(): void
    {
        $this->stopOn(
            "SELECT id FROM schedule_exceptions WHERE kind = 'extra_hours' ORDER BY id",
            'an extra-hours exception would lose its consult length and modes, and the way up refuses it without them',
        );

        DB::unprepared(<<<'SQL'
            DROP TRIGGER slots_taken_delete_guard ON slots;
            DROP FUNCTION slots_taken_delete_guard();
            DROP TRIGGER slots_release_guard ON slots;
            DROP FUNCTION slots_release_guard();
            DROP INDEX slots_taken_index, slots_prune_index, schedule_exceptions_doctor_ends_index;
            ALTER TABLE slots
                DROP CONSTRAINT slots_booked_check,
                DROP CONSTRAINT slots_free_no_booking_check,
                DROP COLUMN release_to,
                DROP COLUMN speciality_id;
            ALTER TABLE schedule_exceptions
                DROP CONSTRAINT schedule_exceptions_extra_no_overlap,
                DROP CONSTRAINT schedule_exceptions_extra_hours_check,
                DROP CONSTRAINT schedule_exceptions_length_check,
                DROP CONSTRAINT schedule_exceptions_times_mark_check,
                DROP CONSTRAINT schedule_exceptions_whole_slots_check,
                DROP COLUMN created_by,
                DROP COLUMN slot_minutes,
                DROP COLUMN modes,
                DROP COLUMN speciality_id;
            ALTER TABLE schedule_templates
                DROP CONSTRAINT schedule_templates_no_overlap,
                DROP CONSTRAINT schedule_templates_whole_slots_check,
                DROP CONSTRAINT schedule_templates_times_mark_check;
            SQL);
    }

    /** Stops the migration, naming the rows it cannot bring into the rule: it never guesses a value. */
    private function stopOn(string $sql, string $why): void
    {
        $ids = array_column(DB::select($sql), 'id');
        if ($ids !== []) {
            throw new RuntimeException(sprintf('2026_12_22_011030 stops: %s. %d row(s): %s. On a local database run sample:reset first.', $why, count($ids), implode(', ', $ids)));
        }
    }
};
