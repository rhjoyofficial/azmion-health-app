<?php

declare(strict_types=1);

use App\Core\Database\RowVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M03 duty roster (plan-WP-11 decisions 40 to 43).
 *
 * - duty_shifts: a shift is a draft until it is published, can be cancelled, and keeps the hourly rate it closed with.
 *   A LIVE shift is published and planned or active, here and everywhere else. Who published and who cancelled is always
 *   named. A closed shift is frozen: the pay is counted from its hours and its rate.
 * - duty_shift_members_one_place_guard: a doctor is never on two shifts at one time, cancelled ones aside. It meets other
 *   writers on the doctor's doctor_calendars row (a real write), and a seat given meets new times of the same shift on
 *   the duty_shifts row (a real write of the seat's trigger; it fires by name before WP-03's overlap guard, so that one
 *   reads the settled times too). A change of availability does not run it, so a duty status flip never waits for a
 *   roster edit.
 * - a seat with checked_out_at was ended while the shift ran, and holds the doctor no longer: neither this guard nor
 *   slots_shift_window_guard counts it. duty_shift_members_reopen_guard asks both questions of a new seat again (another
 *   shift, a held or booked slot) when a planner opens such a seat.
 * - duty_shifts_publish_overlap_guard: WP-03's own check for held and booked slots, run again when a shift becomes live.
 * - duty_shifts_supervisor_guard: a live shift has a supervisor when the transaction ends (deferred, so a swap is delete
 *   then insert). In a RefreshDatabase test it runs only after SET CONSTRAINTS ALL IMMEDIATE.
 * - slots_shift_window_guard: a belt against a coding mistake. No slot of a doctor becomes free inside that doctor's live
 *   shift, and none is moved into it. A patient who lets go inside a live shift is never refused: the slot ends blocked.
 *   It takes no lock; the calendar lock of the Actions is what holds the rule against a race.
 * - duty_status_events: evidence, append-only through doctors_refuse_change() (011000).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->stopOn(
            "SELECT id FROM duty_shifts WHERE (kind, rate_setting_key) NOT IN (
                ('instant_gp','shifts.rate.instant_gp_hour_taka'),
                ('speciality','shifts.rate.speciality_hour_taka'),
                ('chat_review','shifts.rate.chat_review_hour_taka')) ORDER BY id",
            'the rate setting of a shift does not match its kind',
        );
        $this->stopOn(
            "SELECT id FROM duty_shifts WHERE (kind = 'speciality') <> (speciality_id IS NOT NULL) ORDER BY id",
            'a speciality shift names no speciality, or another kind names one',
        );
        $this->stopOn(
            "SELECT id FROM duty_shifts s WHERE status = 'active'
                AND NOT EXISTS (SELECT 1 FROM duty_shift_members m WHERE m.duty_shift_id = s.id AND m.role = 'supervisor') ORDER BY id",
            'an active shift has no supervisor',
        );
        $this->stopOn(
            'SELECT DISTINCT a.doctor_id AS id FROM duty_shift_members a JOIN duty_shifts sa ON sa.id = a.duty_shift_id
                JOIN duty_shift_members b ON b.doctor_id = a.doctor_id AND b.duty_shift_id <> a.duty_shift_id
                JOIN duty_shifts sb ON sb.id = b.duty_shift_id AND tstzrange(sa.starts_at, sa.ends_at) && tstzrange(sb.starts_at, sb.ends_at)
              ORDER BY 1',
            'a doctor is on two shifts at one time',
        );

        Schema::table('duty_shifts', function (Blueprint $table): void {
            $table->timestampTz('published_at', 6)->nullable();
            $table->foreignUuid('published_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $table->timestampTz('cancelled_at', 6)->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $table->text('cancel_reason')->nullable();
            // Copied from the setting when the shift closes (spec/08), so a later change of the rate pays nobody twice.
            $table->bigInteger('hourly_rate_taka')->nullable();
        });

        Schema::create('duty_status_events', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('duty_shift_member_id')->constrained('duty_shift_members')->restrictOnDelete();
            $table->text('from_status')->nullable();
            $table->text('to_status');
            $table->foreignUuid('changed_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $table->text('reason')->nullable();
            $table->timestampTz('changed_at', 6);
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));

            // Q: the duty history of one seat (also serves the member foreign key).
            $table->index(['duty_shift_member_id', 'changed_at']);
        });

        DB::unprepared(<<<'SQL'
            -- The older schema knows only who made the shift.
            UPDATE duty_shifts SET published_at = starts_at, published_by = created_by WHERE status <> 'planned';
            -- The rate as the settings stand in this database now, read as SettingsService reads it: per level the newest
            -- change in force that was not cancelled, the speciality before global, then the stored default. The last line is
            -- only for a database whose settings were never seeded (the defaults of database/data/settings-catalogue.php).
            WITH standing AS (
                SELECT DISTINCT ON (c.key, c.scope_type, c.scope_id) c.key, c.scope_type, c.scope_id, c.action, c.new_value
                  FROM setting_changes c
                 WHERE c.key LIKE 'shifts.rate.%' AND c.action <> 'cancel' AND c.effective_from <= now()
                   AND NOT EXISTS (SELECT 1 FROM setting_changes x WHERE x.cancels_change_id = c.id)
                 ORDER BY c.key, c.scope_type, c.scope_id, c.effective_from DESC, c.version DESC
            )
            UPDATE duty_shifts s SET hourly_rate_taka = coalesce(
                (SELECT (v.new_value #>> '{}')::bigint FROM standing v WHERE v.key = s.rate_setting_key AND v.action = 'set'
                    AND v.scope_type = 'speciality' AND v.scope_id = s.speciality_id),
                (SELECT (v.new_value #>> '{}')::bigint FROM standing v WHERE v.key = s.rate_setting_key AND v.action = 'set'
                    AND v.scope_type = 'global'),
                (SELECT (d.default_value #>> '{}')::bigint FROM setting_definitions d WHERE d.key = s.rate_setting_key),
                CASE s.kind WHEN 'instant_gp' THEN 400 WHEN 'speciality' THEN 600 ELSE 300 END)
             WHERE s.status = 'closed';

            ALTER TABLE duty_shifts DROP CONSTRAINT duty_shifts_status_check;
            ALTER TABLE duty_shifts
                ADD CONSTRAINT duty_shifts_status_check CHECK (status IN ('planned','active','closed','cancelled')),
                ADD CONSTRAINT duty_shifts_rate_key_check CHECK (
                    (kind = 'instant_gp' AND rate_setting_key = 'shifts.rate.instant_gp_hour_taka')
                    OR (kind = 'speciality' AND rate_setting_key = 'shifts.rate.speciality_hour_taka')
                    OR (kind = 'chat_review' AND rate_setting_key = 'shifts.rate.chat_review_hour_taka')),
                ADD CONSTRAINT duty_shifts_speciality_check CHECK ((kind = 'speciality') = (speciality_id IS NOT NULL)),
                ADD CONSTRAINT duty_shifts_published_check CHECK (status NOT IN ('active','closed') OR published_at IS NOT NULL),
                ADD CONSTRAINT duty_shifts_published_by_check CHECK (published_at IS NULL OR published_by IS NOT NULL),
                ADD CONSTRAINT duty_shifts_cancelled_check CHECK ((status = 'cancelled') = (cancelled_at IS NOT NULL)),
                ADD CONSTRAINT duty_shifts_cancelled_by_check CHECK (cancelled_at IS NULL OR cancelled_by IS NOT NULL),
                ADD CONSTRAINT duty_shifts_hourly_rate_check CHECK (hourly_rate_taka >= 0),
                ADD CONSTRAINT duty_shifts_closed_rate_check CHECK (status <> 'closed' OR hourly_rate_taka IS NOT NULL);
            -- Q: the live shifts: who is on duty now, the tick, the hours the slot rule leaves out.
            CREATE INDEX duty_shifts_live_index ON duty_shifts (starts_at)
                WHERE published_at IS NOT NULL AND status IN ('planned','active');

            CREATE OR REPLACE FUNCTION duty_shifts_closed_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                -- An UPDATE that changes nothing is a row lock.
                IF (to_jsonb(NEW) - 'updated_at') = (to_jsonb(OLD) - 'updated_at') THEN
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'duty shift % is closed: this UPDATE is refused', OLD.id USING ERRCODE = 'restrict_violation';
            END;
            $$;
            CREATE TRIGGER duty_shifts_closed_guard BEFORE UPDATE ON duty_shifts
                FOR EACH ROW WHEN (OLD.status = 'closed') EXECUTE FUNCTION duty_shifts_closed_guard();

            -- Published, or a cancelled shift brought back: no patient may hold a time inside it.
            CREATE CONSTRAINT TRIGGER duty_shifts_publish_overlap_guard
                AFTER UPDATE OF published_at, status ON duty_shifts
                NOT DEFERRABLE
                FOR EACH ROW WHEN (NEW.published_at IS NOT NULL AND NEW.status IN ('planned','active')
                    AND (OLD.published_at IS NULL OR OLD.status = 'cancelled'))
                EXECUTE FUNCTION duty_shifts_overlap_guard();

            -- A row of this table can never be put right, so a wrong word is refused.
            ALTER TABLE duty_status_events
                ADD CONSTRAINT duty_status_events_from_status_check CHECK (from_status IN ('off','available','busy','away')),
                ADD CONSTRAINT duty_status_events_to_status_check CHECK (to_status IN ('off','available','busy','away'));

            CREATE TRIGGER duty_status_events_append_only BEFORE UPDATE OR DELETE ON duty_status_events
                FOR EACH ROW EXECUTE FUNCTION doctors_refuse_change();
            CREATE TRIGGER duty_status_events_no_truncate BEFORE TRUNCATE ON duty_status_events
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            -- Refuses when the doctor sits on another shift that overlaps this one.
            CREATE OR REPLACE FUNCTION duty_shift_one_place_refuse(p_doctor_id uuid, p_shift_id uuid) RETURNS void
            LANGUAGE plpgsql AS $$
            DECLARE
                clash_id uuid;
            BEGIN
                -- A real write on the doctor's calendar row, made when it is missing: two seats given at the same moment
                -- meet here, and at REPEATABLE READ the later one fails instead of not seeing the first. It comes after the
                -- member or shift row, so the Action must hold this row already (CalendarLock, decision 31).
                INSERT INTO doctor_calendars (doctor_id) VALUES (p_doctor_id)
                    ON CONFLICT (doctor_id) DO UPDATE SET updated_at = doctor_calendars.updated_at;
                SELECT other.id INTO clash_id
                  FROM duty_shifts mine
                  JOIN duty_shift_members seat ON seat.doctor_id = p_doctor_id AND seat.duty_shift_id <> mine.id AND seat.checked_out_at IS NULL
                  JOIN duty_shifts other ON other.id = seat.duty_shift_id
                 WHERE mine.id = p_shift_id AND mine.status <> 'cancelled' AND other.status <> 'cancelled'
                   AND tstzrange(other.starts_at, other.ends_at) && tstzrange(mine.starts_at, mine.ends_at)
                 LIMIT 1;
                IF clash_id IS NOT NULL THEN
                    RAISE EXCEPTION 'doctor % is already on duty shift % at that time', p_doctor_id, clash_id
                        USING ERRCODE = 'check_violation';
                END IF;
            END;
            $$;

            CREATE OR REPLACE FUNCTION duty_shift_members_one_place_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                seat record;
            BEGIN
                IF TG_TABLE_NAME = 'duty_shift_members' THEN
                    -- A real write first: a seat given and new times of that shift in two transactions meet on the shift row.
                    UPDATE duty_shifts SET updated_at = updated_at WHERE id = NEW.duty_shift_id;
                    PERFORM duty_shift_one_place_refuse(NEW.doctor_id, NEW.duty_shift_id);
                ELSE
                    FOR seat IN SELECT doctor_id FROM duty_shift_members WHERE duty_shift_id = NEW.id ORDER BY doctor_id LOOP
                        PERFORM duty_shift_one_place_refuse(seat.doctor_id, NEW.id);
                    END LOOP;
                END IF;
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER duty_shift_members_one_place_guard
                AFTER INSERT OR UPDATE OF duty_shift_id, doctor_id ON duty_shift_members
                NOT DEFERRABLE
                FOR EACH ROW EXECUTE FUNCTION duty_shift_members_one_place_guard();
            CREATE CONSTRAINT TRIGGER duty_shift_members_reopen_guard
                AFTER UPDATE OF checked_out_at ON duty_shift_members
                NOT DEFERRABLE
                FOR EACH ROW WHEN (OLD.checked_out_at IS NOT NULL AND NEW.checked_out_at IS NULL)
                EXECUTE FUNCTION duty_shift_members_one_place_guard();
            CREATE CONSTRAINT TRIGGER duty_shift_members_reopen_overlap_guard
                AFTER UPDATE OF checked_out_at ON duty_shift_members
                NOT DEFERRABLE
                FOR EACH ROW WHEN (OLD.checked_out_at IS NOT NULL AND NEW.checked_out_at IS NULL)
                EXECUTE FUNCTION duty_shift_members_overlap_guard();
            -- New times, or a cancelled shift brought back.
            CREATE CONSTRAINT TRIGGER duty_shifts_one_place_guard
                AFTER UPDATE OF starts_at, ends_at, status ON duty_shifts
                NOT DEFERRABLE
                FOR EACH ROW WHEN (NEW.starts_at <> OLD.starts_at OR NEW.ends_at <> OLD.ends_at
                    OR (OLD.status = 'cancelled' AND NEW.status <> 'cancelled'))
                EXECUTE FUNCTION duty_shift_members_one_place_guard();

            CREATE OR REPLACE FUNCTION duty_shifts_supervisor_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                shift_id uuid;
            BEGIN
                IF TG_TABLE_NAME = 'duty_shifts' THEN
                    shift_id := NEW.id;
                ELSE
                    shift_id := OLD.duty_shift_id;
                END IF;
                -- A real write first: "publish" and "take the supervisor off" in two transactions meet on the shift row.
                UPDATE duty_shifts SET updated_at = updated_at WHERE id = shift_id;
                IF EXISTS (SELECT 1 FROM duty_shifts
                            WHERE id = shift_id AND published_at IS NOT NULL AND status IN ('planned','active'))
                   AND NOT EXISTS (SELECT 1 FROM duty_shift_members WHERE duty_shift_id = shift_id AND role = 'supervisor') THEN
                    RAISE EXCEPTION 'live duty shift % has no supervisor', shift_id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER duty_shifts_supervisor_guard
                AFTER INSERT OR UPDATE OF status, published_at ON duty_shifts
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION duty_shifts_supervisor_guard();
            CREATE CONSTRAINT TRIGGER duty_shift_members_supervisor_guard
                AFTER DELETE OR UPDATE OF role, duty_shift_id ON duty_shift_members
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION duty_shifts_supervisor_guard();

            CREATE OR REPLACE FUNCTION slots_shift_window_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                shift_id uuid;
            BEGIN
                IF NEW.status NOT IN ('open','held') THEN
                    RETURN NEW;
                END IF;
                IF TG_OP = 'UPDATE' THEN
                    -- The same time of the same doctor, and the status stays (the reconcile names it for every row) or a free
                    -- slot is held: that row was free.
                    IF (NEW.doctor_id, NEW.starts_at, NEW.ends_at) = (OLD.doctor_id, OLD.starts_at, OLD.ends_at)
                       AND (NEW.status IS NOT DISTINCT FROM OLD.status OR (NEW.status = 'held' AND OLD.status = 'open')) THEN
                        RETURN NEW;
                    END IF;
                END IF;
                SELECT s.id INTO shift_id
                  FROM duty_shift_members m JOIN duty_shifts s ON s.id = m.duty_shift_id
                 WHERE m.doctor_id = NEW.doctor_id AND m.checked_out_at IS NULL AND s.published_at IS NOT NULL AND s.status IN ('planned','active')
                   AND tstzrange(s.starts_at, s.ends_at) && tstzrange(NEW.starts_at, NEW.ends_at)
                 LIMIT 1;
                IF shift_id IS NOT NULL THEN
                    -- Letting go is never refused; the time just does not come back on sale.
                    IF TG_OP = 'UPDATE' AND NEW.status = 'open' AND OLD.status IN ('held','booked') THEN
                        NEW.status := 'blocked';
                        RETURN NEW;
                    END IF;
                    RAISE EXCEPTION 'doctor % is on duty shift % at that time: the slot cannot be %', NEW.doctor_id, shift_id, NEW.status
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER slots_shift_window_guard BEFORE INSERT OR UPDATE OF status, doctor_id, starts_at, ends_at ON slots
                FOR EACH ROW EXECUTE FUNCTION slots_shift_window_guard();
            SQL);

        RowVersion::guard('duty_shifts');
    }

    public function down(): void
    {
        $this->stopOn(
            "SELECT id FROM duty_shifts WHERE status = 'cancelled' ORDER BY id",
            'a shift is cancelled, a status the older schema does not know',
        );

        RowVersion::unguard('duty_shifts');

        DB::unprepared(<<<'SQL'
            DROP TRIGGER slots_shift_window_guard ON slots;
            DROP FUNCTION slots_shift_window_guard();
            DROP TRIGGER duty_shifts_publish_overlap_guard ON duty_shifts;
            DROP TRIGGER duty_shifts_closed_guard ON duty_shifts;
            DROP FUNCTION duty_shifts_closed_guard();
            DROP TRIGGER duty_shift_members_supervisor_guard ON duty_shift_members;
            DROP TRIGGER duty_shifts_supervisor_guard ON duty_shifts;
            DROP FUNCTION duty_shifts_supervisor_guard();
            DROP TRIGGER duty_shifts_one_place_guard ON duty_shifts;
            DROP TRIGGER duty_shift_members_reopen_overlap_guard ON duty_shift_members;
            DROP TRIGGER duty_shift_members_reopen_guard ON duty_shift_members;
            DROP TRIGGER duty_shift_members_one_place_guard ON duty_shift_members;
            DROP FUNCTION duty_shift_members_one_place_guard();
            DROP FUNCTION duty_shift_one_place_refuse(uuid, uuid);

            DROP TABLE duty_status_events;

            DROP INDEX duty_shifts_live_index;
            ALTER TABLE duty_shifts
                DROP CONSTRAINT duty_shifts_status_check,
                DROP CONSTRAINT duty_shifts_rate_key_check,
                DROP CONSTRAINT duty_shifts_speciality_check,
                DROP CONSTRAINT duty_shifts_published_check,
                DROP CONSTRAINT duty_shifts_published_by_check,
                DROP CONSTRAINT duty_shifts_cancelled_check,
                DROP CONSTRAINT duty_shifts_cancelled_by_check,
                DROP CONSTRAINT duty_shifts_hourly_rate_check,
                DROP CONSTRAINT duty_shifts_closed_rate_check,
                DROP COLUMN published_at,
                DROP COLUMN published_by,
                DROP COLUMN cancelled_at,
                DROP COLUMN cancelled_by,
                DROP COLUMN cancel_reason,
                DROP COLUMN hourly_rate_taka;
            ALTER TABLE duty_shifts
                ADD CONSTRAINT duty_shifts_status_check CHECK (status IN ('planned','active','closed'));
            SQL);
    }

    /** Stops the migration, naming the rows it cannot bring into the rule: it never guesses a value. */
    private function stopOn(string $sql, string $why): void
    {
        $ids = array_column(DB::select($sql), 'id');
        if ($ids !== []) {
            throw new RuntimeException(sprintf('2026_12_22_011040 stops: %s. %d row(s): %s. On a local database run sample:reset first.', $why, count($ids), implode(', ', $ids)));
        }
    }
};
