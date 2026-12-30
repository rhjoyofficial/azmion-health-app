<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The patient's side of a prescription (plan-WP-17, "Database first", decisions 5, 26, 36, 37 and 39).
 *
 * - `prescription_change_watch`: a change or a cancel that somebody of the patient's side has to open. One row for each of the two, because
 *   the paper that came with a change can be cancelled later, and that is news again.
 * - `prescription_starts`: "I have the medicine", one day for the whole paper. Medicines nothing rings for need a first day too.
 * - `medication_reminders`: the pattern of the days. Two functions say on which days one rings and which is the last; page and job ask them.
 *   A check at the end of the transaction holds reminder and line together, and a line that continues another behind that one.
 * - `doctor_chats`: one report after a consult, also when two are sent at once.
 * - `prescription_private_warnings`: what a doctor was warned of and answered about a medicine the patient has shown to this doctor alone.
 *   `prescription_warnings` and the signed record say it without the name, because more people read those.
 * - `message_logs`: two new words for "who is asked again before it leaves", for news about a prescription and for a private note.
 *
 * The way back refuses as soon as one prescription is there, like the migration before.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::unprepared(self::WATCH);
        DB::unprepared(self::DAYS);
        DB::unprepared(self::HELD_TOGETHER);
        DB::unprepared(self::CIRCLES);
    }

    public function down(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::unprepared(self::DOWN);
    }

    private const string WATCH = <<<'SQL'
        CREATE TABLE prescription_change_watch (
            id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
            version_id uuid NOT NULL,
            what text NOT NULL,
            told_at timestamptz(6) NOT NULL,
            opened_at timestamptz(6) NULL,
            opened_by uuid NULL,
            created_at timestamptz(6) NOT NULL DEFAULT now(),
            updated_at timestamptz(6) NOT NULL DEFAULT now(),
            -- Also serves the version_id foreign key.
            CONSTRAINT prescription_change_watch_version_what_unique UNIQUE (version_id, what),
            CONSTRAINT prescription_change_watch_version_id_foreign FOREIGN KEY (version_id) REFERENCES prescription_versions (id) ON DELETE RESTRICT,
            CONSTRAINT prescription_change_watch_opened_by_foreign FOREIGN KEY (opened_by) REFERENCES users (id) ON DELETE RESTRICT,
            CONSTRAINT prescription_change_watch_what_check CHECK (what IN ('changed','cancelled')),
            CONSTRAINT prescription_change_watch_opened_check CHECK (num_nulls(opened_at, opened_by) IN (0, 2))
        );
        -- Q9: a change that nobody has opened.
        CREATE INDEX prescription_change_watch_open_index ON prescription_change_watch (told_at) WHERE opened_at IS NULL;
        CREATE INDEX prescription_change_watch_opened_by_index ON prescription_change_watch (opened_by);

        CREATE TABLE prescription_starts (
            id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
            version_id uuid NOT NULL,
            starts_on date NOT NULL,
            said_by uuid NOT NULL,
            created_at timestamptz(6) NOT NULL DEFAULT now(),
            updated_at timestamptz(6) NOT NULL DEFAULT now(),
            CONSTRAINT prescription_starts_version_unique UNIQUE (version_id),
            CONSTRAINT prescription_starts_version_id_foreign FOREIGN KEY (version_id) REFERENCES prescription_versions (id) ON DELETE RESTRICT,
            CONSTRAINT prescription_starts_said_by_foreign FOREIGN KEY (said_by) REFERENCES users (id) ON DELETE RESTRICT
        );
        CREATE INDEX prescription_starts_said_by_index ON prescription_starts (said_by);

        -- Q: what was signed in the last months and still counts (the round for "until the next visit"), and what has no record yet.
        CREATE INDEX prescription_versions_signed_at_index ON prescription_versions (signed_at) WHERE signed_at IS NOT NULL;
        -- Q6: the round for the papers takes the one whose last try is the longest ago first, so the index stands in that order.
        DROP INDEX prescription_versions_no_pdf_index;
        CREATE INDEX prescription_versions_no_pdf_index ON prescription_versions (updated_at, id) WHERE signed_at IS NOT NULL AND pdf_file_id IS NULL;

        ALTER TABLE prescription_warnings ADD CONSTRAINT prescription_warnings_id_version_unique UNIQUE (id, version_id);
        CREATE TABLE prescription_private_warnings (
            warning_id uuid NOT NULL PRIMARY KEY,
            version_id uuid NOT NULL,
            conflict_id uuid NOT NULL,
            detail_enc text NOT NULL,
            reason_enc text NULL,
            created_at timestamptz(6) NOT NULL DEFAULT now(),
            updated_at timestamptz(6) NOT NULL DEFAULT now(),
            CONSTRAINT prescription_private_warnings_warning_foreign FOREIGN KEY (warning_id, version_id)
                REFERENCES prescription_warnings (id, version_id) ON DELETE CASCADE,
            CONSTRAINT prescription_private_warnings_conflict_id_foreign FOREIGN KEY (conflict_id)
                REFERENCES prescription_private_conflicts (id) ON DELETE RESTRICT
        );
        CREATE INDEX prescription_private_warnings_version_id_index ON prescription_private_warnings (version_id);
        CREATE INDEX prescription_private_warnings_conflict_id_index ON prescription_private_warnings (conflict_id);
        -- Frozen with the signature, like every row of a version.
        CREATE TRIGGER prescription_private_warnings_signed_guard BEFORE INSERT OR UPDATE OR DELETE ON prescription_private_warnings
            FOR EACH ROW EXECUTE FUNCTION prescription_children_guard();
        CREATE TRIGGER prescription_private_warnings_no_truncate BEFORE TRUNCATE ON prescription_private_warnings
            FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

        CREATE UNIQUE INDEX doctor_chats_one_report_per_consult ON doctor_chats (consult_id) WHERE origin = 'report_followup';
        SQL;

    private const string DAYS = <<<'SQL'
        DO $do$
        BEGIN
            IF EXISTS (SELECT 1 FROM medication_reminders) THEN
                RAISE EXCEPTION 'reminders without a pattern of days exist: delete them first, they are made again from the signed lines';
            END IF;
        END;
        $do$;

        CREATE OR REPLACE FUNCTION rx_times_differ(times time[]) RETURNS boolean
        LANGUAGE sql IMMUTABLE PARALLEL SAFE AS $$
            SELECT count(*) = count(DISTINCT t) FROM unnest(times) AS t
        $$;

        ALTER TABLE medication_reminders
            ADD COLUMN step_days smallint NOT NULL DEFAULT 1,
            ADD COLUMN week_days smallint[] NULL,
            ADD COLUMN month_day smallint NULL,
            ADD COLUMN minutes_before smallint NOT NULL DEFAULT 0,
            ADD CONSTRAINT medication_reminders_step_days_check CHECK (step_days BETWEEN 1 AND 90),
            ADD CONSTRAINT medication_reminders_week_days_check CHECK (week_days IS NULL OR rx_week_days_ok(week_days)),
            ADD CONSTRAINT medication_reminders_month_day_check CHECK (month_day BETWEEN 1 AND 28),
            ADD CONSTRAINT medication_reminders_minutes_before_check CHECK (minutes_before BETWEEN 0 AND 240),
            -- Two bells at one time would be a dose twice.
            ADD CONSTRAINT medication_reminders_times_differ_check CHECK (rx_times_differ(times_local)),
            ADD CONSTRAINT medication_reminders_pattern_check CHECK ((step_days > 1)::int + num_nonnulls(week_days, month_day) <= 1);
        DROP INDEX medication_reminders_prescription_item_id_index;
        CREATE UNIQUE INDEX medication_reminders_item_unique ON medication_reminders (prescription_item_id);
        -- Q: what may ring today, for everybody (the running job).
        CREATE INDEX medication_reminders_running_index ON medication_reminders (ends_on, starts_on) WHERE is_active;

        -- Whether a day is one of the pattern, without looking at the end.
        CREATE OR REPLACE FUNCTION medication_reminder_fits(starts_on date, step_days smallint, week_days smallint[], month_day smallint, day date)
            RETURNS boolean LANGUAGE sql IMMUTABLE PARALLEL SAFE AS $$
            SELECT CASE
                WHEN week_days IS NOT NULL THEN extract(isodow FROM day)::smallint = ANY (week_days)
                WHEN month_day IS NOT NULL THEN extract(day FROM day)::smallint = month_day
                ELSE (day - starts_on) % step_days = 0
            END
        $$;

        CREATE OR REPLACE FUNCTION medication_reminder_rings_on(starts_on date, ends_on date, step_days smallint, week_days smallint[], month_day smallint, day date)
            RETURNS boolean LANGUAGE sql IMMUTABLE PARALLEL SAFE AS $$
            SELECT day BETWEEN starts_on AND ends_on AND medication_reminder_fits(starts_on, step_days, week_days, month_day, day)
        $$;

        -- The day of the last time: the times_total-th day of the pattern, or the last day of the pattern within the days. The same sums as
        -- DosePlan::lastDay(); a test holds the two together for every first day of a year.
        CREATE OR REPLACE FUNCTION medication_reminder_last_day(starts_on date, step_days smallint, week_days smallint[], month_day smallint, times integer, days integer)
            RETURNS date LANGUAGE sql IMMUTABLE PARALLEL SAFE AS $$
            SELECT CASE
                WHEN num_nonnulls(week_days, month_day) > 0 THEN (
                    SELECT starts_on + n FROM generate_series(0, times * (CASE WHEN month_day IS NULL THEN 7 ELSE 31 END) + 31) n
                    WHERE medication_reminder_fits(starts_on, step_days, week_days, month_day, starts_on + n)
                    ORDER BY n OFFSET times - 1 LIMIT 1)
                WHEN times IS NOT NULL THEN starts_on + (times - 1) * step_days
                ELSE starts_on + ((days - 1) / step_days) * step_days
            END
        $$;
        SQL;

    private const string HELD_TOGETHER = <<<'SQL'
        CREATE OR REPLACE FUNCTION medication_reminder_line_guard() RETURNS trigger LANGUAGE plpgsql AS $$
        DECLARE
            r medication_reminders;
            line prescription_items;
            version_status text;
            step smallint;
            before record;
            next_day date;
        BEGIN
            -- The row as it is at the end, not as it was when the trigger was noted down.
            SELECT * INTO r FROM medication_reminders WHERE id = NEW.id;
            IF NOT FOUND THEN
                RETURN NULL;
            END IF;
            SELECT * INTO line FROM prescription_items WHERE id = r.prescription_item_id;
            SELECT status INTO version_status FROM prescription_versions WHERE id = line.version_id;
            IF r.is_active AND version_status <> 'signed' THEN
                RAISE EXCEPTION 'medication_reminders: the prescription of reminder % is %, nothing may ring for it', r.id, version_status
                    USING ERRCODE = 'check_violation';
            END IF;

            step := CASE
                WHEN line.schedule_kind IN ('marks','weekly','monthly') THEN 1
                WHEN line.schedule_kind = 'every_days' THEN line.step_days
                WHEN line.schedule_kind = 'every_hours' AND line.every_hours IN (1,2,3,4,6,8,12,24) THEN 1
                WHEN line.schedule_kind = 'every_hours' AND line.every_hours IN (48,72) THEN line.every_hours / 24
            END;
            IF step IS NULL THEN
                RAISE EXCEPTION 'medication_reminders: nothing rings for a line taken "%"', line.schedule_kind USING ERRCODE = 'check_violation';
            END IF;
            IF r.step_days <> step OR r.month_day IS DISTINCT FROM line.month_day
                OR (SELECT array_agg(d ORDER BY d) FROM unnest(r.week_days) d) IS DISTINCT FROM (SELECT array_agg(d ORDER BY d) FROM unnest(line.week_days) d)
                OR r.minutes_before <> (CASE WHEN line.timing_kind = 'before_food' THEN coalesce(line.timing_minutes, 0) ELSE 0 END) THEN
                RAISE EXCEPTION 'medication_reminders: reminder % has another pattern than its line', r.id USING ERRCODE = 'check_violation';
            END IF;
            IF NOT line.until_next_visit AND r.ends_on IS DISTINCT FROM
                medication_reminder_last_day(r.starts_on, r.step_days, r.week_days, r.month_day, line.times_total::integer, line.duration_days::integer) THEN
                RAISE EXCEPTION 'medication_reminders: reminder % does not end on the day of the last time', r.id USING ERRCODE = 'check_violation';
            END IF;

            -- This one behind the line it continues, and the ones that continue this one behind it.
            FOR before IN
                SELECT b.starts_on, b.ends_on, b.week_days, b.month_day, i.duration_days, a.starts_on AS follows_on
                    FROM medication_reminders a
                    JOIN prescription_items c ON c.id = a.prescription_item_id
                    JOIN prescription_items i ON i.id = c.continues_item_id
                    JOIN medication_reminders b ON b.prescription_item_id = i.id
                    WHERE a.prescription_item_id = line.id OR b.prescription_item_id = line.id
            LOOP
                next_day := CASE WHEN num_nonnulls(before.week_days, before.month_day) > 0 THEN before.ends_on + 1
                    ELSE before.starts_on + before.duration_days END;
                IF before.follows_on IS DISTINCT FROM next_day THEN
                    RAISE EXCEPTION 'medication_reminders: a line that continues another begins on the day after it, %, not %', next_day, before.follows_on
                        USING ERRCODE = 'check_violation';
                END IF;
            END LOOP;

            RETURN NULL;
        END;
        $$;
        CREATE CONSTRAINT TRIGGER medication_reminders_line AFTER INSERT OR UPDATE ON medication_reminders
            DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION medication_reminder_line_guard();
        SQL;

    private const string CIRCLES = <<<'SQL'
        ALTER TABLE message_logs
            DROP CONSTRAINT message_logs_circle_check,
            DROP CONSTRAINT message_logs_circle_person_check,
            ADD CONSTRAINT message_logs_circle_check CHECK (circle IN
                ('login','side','side_payments','side_prescriptions','side_hidden_item','payer','critical','number')),
            ADD CONSTRAINT message_logs_circle_person_check CHECK (
                circle NOT IN ('side','side_payments','side_prescriptions','side_hidden_item','critical') OR person_id IS NOT NULL OR status NOT IN ('queued','waiting'));
        SQL;

    private const string DOWN = <<<'SQL'
        DO $do$
        DECLARE
            n integer;
        BEGIN
            SELECT count(*) INTO n FROM prescriptions;
            IF n > 0 THEN
                RAISE EXCEPTION 'there are % prescriptions or drafts: the way back would lose who opened a change and how a reminder rings', n;
            END IF;
        END;
        $do$;

        DROP TRIGGER medication_reminders_line ON medication_reminders;
        DROP FUNCTION medication_reminder_line_guard();
        DROP FUNCTION medication_reminder_last_day(date, smallint, smallint[], smallint, integer, integer);
        DROP FUNCTION medication_reminder_rings_on(date, date, smallint, smallint[], smallint, date);
        DROP FUNCTION medication_reminder_fits(date, smallint, smallint[], smallint, date);
        DROP INDEX medication_reminders_running_index, medication_reminders_item_unique;
        CREATE INDEX medication_reminders_prescription_item_id_index ON medication_reminders (prescription_item_id);
        ALTER TABLE medication_reminders
            DROP CONSTRAINT medication_reminders_times_differ_check,
            DROP COLUMN step_days, DROP COLUMN week_days, DROP COLUMN month_day, DROP COLUMN minutes_before;
        DROP FUNCTION rx_times_differ(time[]);

        -- A message of a circle that is not known any more is not sent; the word would not fit the old list.
        UPDATE message_logs SET circle = 'side' WHERE circle IN ('side_prescriptions','side_hidden_item') AND status NOT IN ('queued','waiting');
        DELETE FROM message_logs WHERE circle IN ('side_prescriptions','side_hidden_item');
        ALTER TABLE message_logs
            DROP CONSTRAINT message_logs_circle_check,
            DROP CONSTRAINT message_logs_circle_person_check,
            ADD CONSTRAINT message_logs_circle_check CHECK (circle IN ('login','side','side_payments','payer','critical','number')),
            ADD CONSTRAINT message_logs_circle_person_check CHECK (
                circle NOT IN ('side','side_payments','critical') OR person_id IS NOT NULL OR status NOT IN ('queued','waiting'));

        DROP INDEX prescription_versions_signed_at_index, doctor_chats_one_report_per_consult, prescription_versions_no_pdf_index;
        CREATE INDEX prescription_versions_no_pdf_index ON prescription_versions (signed_at) WHERE signed_at IS NOT NULL AND pdf_file_id IS NULL;
        DROP TABLE prescription_private_warnings;
        ALTER TABLE prescription_warnings DROP CONSTRAINT prescription_warnings_id_version_unique;
        DROP TABLE prescription_starts;
        DROP TABLE prescription_change_watch;
        SQL;
};
