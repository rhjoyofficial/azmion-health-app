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
 *   at most 366 days; two extra-hours blocks of one doctor never overlap.
 * - slots.release_to: what the slot becomes when its hold or booking lets go. slots_release_guard: a taken slot may only
 *   become booked or be released, and a release (a change to 'open') ends as release_to says. So a slot outside the new
 *   hours, or of a doctor who lost bookability meanwhile, never comes back on sale. A change that does not start from
 *   held or booked is not touched: the reconcile reopens a blocked slot itself.
 *   The BEFORE triggers of slots fire in name order: slots_booking_guard, slots_release_guard, slots_shift_window_guard.
 * - slots.speciality_id: the speciality the slot was made for, so a later change of the primary re-prices nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->stopOn(
            'SELECT DISTINCT s.doctor_id AS id FROM slots s
              WHERE NOT EXISTS (SELECT 1 FROM doctor_specialities l WHERE l.doctor_id = s.doctor_id AND l.is_primary) ORDER BY 1',
            'a doctor has slots and no primary speciality',
        );
        $this->stopOn(
            "SELECT id FROM slots WHERE status = 'booked' AND booking_id IS NULL ORDER BY id",
            'a booked slot names no booking',
        );
        $this->stopOn(
            "SELECT id FROM schedule_exceptions WHERE kind = 'extra_hours' ORDER BY id",
            'an extra-hours exception has no consult length and no modes',
        );

        Schema::table('schedule_exceptions', function (Blueprint $table): void {
            $table->foreignUuid('created_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $table->smallInteger('slot_minutes')->nullable();
            $table->rawColumn('modes', 'text[]')->nullable();
            $table->foreignUuid('speciality_id')->nullable()->index()->constrained('specialities')->restrictOnDelete();
        });
        Schema::table('slots', function (Blueprint $table): void {
            $table->text('release_to')->default('open');
            $table->foreignUuid('speciality_id')->nullable()->index()->constrained('specialities')->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
            UPDATE schedule_exceptions e SET created_by = d.user_id FROM doctors d WHERE d.id = e.doctor_id;
            UPDATE slots s SET speciality_id = l.speciality_id
              FROM doctor_specialities l WHERE l.doctor_id = s.doctor_id AND l.is_primary;
            ALTER TABLE schedule_exceptions ALTER COLUMN created_by SET NOT NULL;
            ALTER TABLE slots ALTER COLUMN speciality_id SET NOT NULL;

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
                ADD CONSTRAINT schedule_exceptions_modes_check CHECK (
                    cardinality(modes) > 0 AND modes <@ ARRAY['video','audio']::text[]),
                ADD CONSTRAINT schedule_exceptions_length_check CHECK (ends_at - starts_at <= interval '366 days'),
                ADD CONSTRAINT schedule_exceptions_extra_no_overlap EXCLUDE USING gist (
                    doctor_id WITH =, tstzrange(starts_at, ends_at) WITH &&) WHERE (kind = 'extra_hours');
            -- Q: the exceptions of a doctor that have not ended.
            CREATE INDEX schedule_exceptions_doctor_ends_index ON schedule_exceptions (doctor_id, ends_at);

            ALTER TABLE slots
                ADD CONSTRAINT slots_release_to_check CHECK (release_to IN ('open','blocked','void')),
                ADD CONSTRAINT slots_booked_check CHECK (status <> 'booked' OR booking_id IS NOT NULL);
            -- Q: the times patients hold: the kept list, the clash list, the doctor's day.
            CREATE INDEX slots_taken_index ON slots (doctor_id, starts_at) WHERE status IN ('held','booked');
            -- Q: the prune of old free slots.
            CREATE INDEX slots_prune_index ON slots (ends_at) WHERE status IN ('open','blocked','void');

            CREATE OR REPLACE FUNCTION slots_release_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                -- The reconcile names status for every row it visits: a row whose status stays is let through.
                IF OLD.status NOT IN ('held','booked') OR NEW.status IS NOT DISTINCT FROM OLD.status THEN
                    RETURN NEW;
                END IF;
                IF NEW.status = 'open' THEN
                    NEW.status := NEW.release_to;
                ELSIF NEW.status <> 'booked' THEN
                    RAISE EXCEPTION 'slot % is %: it can be booked or released, not set to %', OLD.id, OLD.status, NEW.status
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER slots_release_guard BEFORE UPDATE OF status ON slots
                FOR EACH ROW EXECUTE FUNCTION slots_release_guard();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER slots_release_guard ON slots;
            DROP FUNCTION slots_release_guard();
            DROP INDEX slots_taken_index, slots_prune_index, schedule_exceptions_doctor_ends_index;
            ALTER TABLE slots
                DROP CONSTRAINT slots_booked_check,
                DROP COLUMN release_to,
                DROP COLUMN speciality_id;
            ALTER TABLE schedule_exceptions
                DROP CONSTRAINT schedule_exceptions_extra_no_overlap,
                DROP CONSTRAINT schedule_exceptions_extra_hours_check,
                DROP CONSTRAINT schedule_exceptions_length_check,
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
