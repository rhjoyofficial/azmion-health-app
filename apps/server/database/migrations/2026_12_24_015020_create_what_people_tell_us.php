<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/*
 * What people tell us (plan-WP-15 "Database first", 015020; decisions 21 to 25, 32, 34 and 40): support chats, the work list of the
 * office, the messages of the contact page.
 *
 * - One question before anything of a case is deleted, support_case_may_go(): the retention door is open, the case ended more than a
 *   year ago, and no legal hold stands on the person, on the consult, on the person of the login that filed it, or on whoever has the
 *   number of the sender. The second door is the sample reset, for a case of a sample login only. The guard of the case and the
 *   guard of each of its lines ask the same question. A line is never changed.
 * - The alarm, the same three columns on chats and contact messages (and on complaints in 015025): a new danger word moves urgent_at,
 *   and then "seen" of the old one cannot stand.
 * - support_tasks: a task names a person, a login or a contact message. The same source told twice is one task (F14). No end without a
 *   word about what happened. `tries` counts the calls that nobody answered, late_told_at that an admin was told.
 * - contact_messages: what was written never changes. A complaint there ends as a real complaint (015025), or as spam by an admin.
 *   handed_over_at: the office found a complaint under another topic and gave it to the admins; from then on only they read it.
 *   `place` puts "I am shown in a video" before the rest of the list.
 * - alarm_phones: the whole numbers of the setting `support.alarm_phones`, sealed; the setting and its history hold a mask and the hash.
 */
return new class extends Migration
{
    private const string OLD_CODES = "'sign_up','sign_in','staff_sign_in','new_device','pin_reset','phone_change_old','phone_change_new',
        'caregiver_invite','consent_proof','assist_session','phone_move_new','doctor_sign_up'";

    public function up(): void
    {
        $this->stopWhen(
            "SELECT string_agg(DISTINCT id::text, ', ') FROM (SELECT id, count(*) OVER (PARTITION BY user_id, kind) AS n FROM support_threads WHERE status <> 'closed') t WHERE n > 1",
            'one login has two open conversations of one kind; close one of each first',
        );
        DB::unprepared('ALTER TABLE otp_codes DROP CONSTRAINT otp_codes_purpose_check,
            ADD CONSTRAINT otp_codes_purpose_check CHECK (purpose IN ('.self::OLD_CODES.",'alarm_phone'))");

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION support_on_hold(person uuid, consult uuid, login uuid, sender bytea) RETURNS boolean
            LANGUAGE sql STABLE AS $$
                SELECT EXISTS (
                    SELECT 1 FROM legal_holds h LEFT JOIN consults c ON c.id = h.consult_id
                     WHERE h.released_at IS NULL AND (
                        h.consult_id = consult
                        OR coalesce(h.person_id, c.person_id) = person
                        OR coalesce(h.person_id, c.person_id) IN (
                            SELECT p.id FROM persons p JOIN users u ON u.id = p.user_id WHERE u.id = login OR u.phone_hash = sender)));
            $$;

            CREATE OR REPLACE FUNCTION support_case_may_go(what text, ended timestamptz, person uuid, consult uuid, login uuid, sender bytea) RETURNS void
            LANGUAGE plpgsql AS $$
            BEGIN
                IF coalesce(current_setting('dorodi.sample_reset', true), '') = 'on'
                   AND EXISTS (SELECT 1 FROM users WHERE id = login AND is_sample) THEN
                    RETURN;
                END IF;
                IF coalesce(current_setting('dorodi.support_retention', true), '') <> 'on' THEN
                    RAISE EXCEPTION '%: rows leave only by retention', what USING ERRCODE = 'restrict_violation';
                END IF;
                IF ended IS NULL OR ended > now() - interval '1 year' THEN
                    RAISE EXCEPTION '%: open, or closed less than a year ago', what USING ERRCODE = 'restrict_violation';
                END IF;
                IF support_on_hold(person, consult, login, sender) THEN
                    RAISE EXCEPTION '%: a legal hold stands on it', what USING ERRCODE = 'restrict_violation';
                END IF;
            END;
            $$;

            CREATE OR REPLACE FUNCTION support_has_role(login uuid, codes text[]) RETURNS boolean
            LANGUAGE sql STABLE AS $$
                SELECT EXISTS (SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id
                                WHERE ur.user_id = login AND ur.revoked_at IS NULL AND r.code = ANY (codes));
            $$;

            CREATE OR REPLACE FUNCTION support_threads_delete_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM support_case_may_go('support_threads', OLD.closed_at, OLD.person_id, NULL, OLD.user_id, NULL);
                RETURN OLD;
            END;
            $$;

            -- A line goes with its case (the case is gone already when the cascade comes here), or when the case itself may go.
            CREATE OR REPLACE FUNCTION support_messages_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE t record;
            BEGIN
                IF TG_OP <> 'DELETE' THEN
                    RAISE EXCEPTION 'append-only table %: % refused', TG_TABLE_NAME, TG_OP USING ERRCODE = 'restrict_violation';
                END IF;
                SELECT closed_at, person_id, user_id INTO t FROM support_threads WHERE id = OLD.thread_id;
                IF FOUND THEN
                    PERFORM support_case_may_go('append-only table support_messages', t.closed_at, t.person_id, NULL, t.user_id, NULL);
                END IF;
                RETURN OLD;
            END;
            $$;
            DROP TRIGGER support_messages_append_only ON support_messages;
            CREATE TRIGGER support_messages_append_only BEFORE UPDATE OR DELETE ON support_messages
                FOR EACH ROW EXECUTE FUNCTION support_messages_guard();
            CREATE TRIGGER support_threads_delete_guard BEFORE DELETE ON support_threads
                FOR EACH ROW EXECUTE FUNCTION support_threads_delete_guard();

            ALTER TABLE support_threads
                ADD COLUMN urgent_at timestamptz(6) NULL,
                ADD COLUMN urgent_seen_at timestamptz(6) NULL,
                ADD COLUMN urgent_seen_by uuid NULL REFERENCES users (id) ON DELETE SET NULL,
                ADD COLUMN last_message_at timestamptz(6) NULL,
                ADD COLUMN last_side text NULL,
                ADD COLUMN first_reply_at timestamptz(6) NULL,
                ADD CONSTRAINT support_threads_last_side_check CHECK (last_side IN ('user','staff')),
                ADD CONSTRAINT support_threads_urgent_seen_check CHECK (urgent_seen_at IS NULL OR (urgent_at IS NOT NULL AND urgent_seen_at >= urgent_at)),
                ADD CONSTRAINT support_threads_reopened_check CHECK (status = 'closed' OR closed_at IS NULL);
            -- Q10: my open conversation; two first messages at once are one conversation (N10).
            CREATE UNIQUE INDEX support_threads_one_open_unique ON support_threads (user_id, kind) WHERE status <> 'closed';
            -- Q9: danger words nobody has looked at.
            CREATE INDEX support_threads_urgent_index ON support_threads (urgent_at) WHERE urgent_at IS NOT NULL AND urgent_seen_at IS NULL;
            CREATE INDEX support_threads_urgent_seen_by_index ON support_threads (urgent_seen_by);
            -- Q: conversations we answered and nobody went on with (closed by themselves after support.auto_close_days).
            CREATE INDEX support_threads_quiet_index ON support_threads (last_message_at) WHERE status = 'waiting_user';

            ALTER TABLE support_tasks
                DROP CONSTRAINT support_tasks_kind_check,
                ALTER COLUMN person_id DROP NOT NULL,
                ADD COLUMN user_id uuid NULL REFERENCES users (id) ON DELETE RESTRICT,
                ADD COLUMN source_type text NULL,
                ADD COLUMN source_id uuid NULL,
                ADD COLUMN tries smallint NOT NULL DEFAULT 0,
                ADD COLUMN done_at timestamptz(6) NULL,
                ADD COLUMN done_by uuid NULL REFERENCES users (id) ON DELETE SET NULL,
                ADD COLUMN late_told_at timestamptz(6) NULL;
            SQL);
        // The old ends had no place for their time, and may have had no word.
        DB::update("UPDATE support_tasks SET done_at = updated_at, outcome_note_enc = coalesce(outcome_note_enc, ?) WHERE status IN ('done','unreachable')", [Crypt::encryptString('not recorded')]);
        DB::unprepared(<<<'SQL'
            ALTER TABLE support_tasks
                ADD CONSTRAINT support_tasks_kind_check CHECK (kind IN
                    ('care_call','call_back','refund_follow_up','data_request_follow_up','critical_alert','locked_out','undelivered','danger_message')),
                ADD CONSTRAINT support_tasks_whom_check CHECK (
                    person_id IS NOT NULL OR user_id IS NOT NULL OR source_type IS NOT DISTINCT FROM 'contact_message'),
                ADD CONSTRAINT support_tasks_source_pair_check CHECK ((source_type IS NULL) = (source_id IS NULL)),
                ADD CONSTRAINT support_tasks_source_word_check CHECK (source_type ~ '^[a-z][a-z_]{2,39}$'),
                ADD CONSTRAINT support_tasks_tries_check CHECK (tries BETWEEN 0 AND 20),
                ADD CONSTRAINT support_tasks_done_check CHECK (
                    status NOT IN ('done','unreachable') OR (done_at IS NOT NULL AND outcome_note_enc IS NOT NULL)),
                ADD CONSTRAINT support_tasks_source_unique UNIQUE (kind, source_type, source_id);
            -- Q18: has another message about the same thing reached somebody, or may one still? (FollowUps, every minute)
            CREATE INDEX message_logs_must_arrive_about_index ON message_logs (about_id, created_at) WHERE must_arrive;
            CREATE INDEX support_tasks_user_id_index ON support_tasks (user_id);
            CREATE INDEX support_tasks_done_by_index ON support_tasks (done_by);

            CREATE TABLE contact_messages (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                number text NOT NULL CONSTRAINT contact_messages_number_unique UNIQUE,
                topic text NOT NULL,
                place smallint NOT NULL GENERATED ALWAYS AS (CASE WHEN topic = 'shown_in_video' THEN 0 ELSE 1 END) STORED,
                name_enc text NOT NULL,
                phone_enc text NULL,
                phone_hash bytea NULL,
                email_enc text NULL,
                body_enc text NOT NULL,
                video_id uuid NULL REFERENCES health_videos (id) ON DELETE SET NULL,
                locale text NOT NULL,
                is_sample boolean NOT NULL DEFAULT false,
                status text NOT NULL DEFAULT 'open',
                urgent_at timestamptz(6) NULL,
                urgent_seen_at timestamptz(6) NULL,
                urgent_seen_by uuid NULL REFERENCES users (id) ON DELETE SET NULL,
                assigned_to uuid NULL REFERENCES users (id) ON DELETE SET NULL,
                due_at timestamptz(6) NOT NULL,
                late_told_at timestamptz(6) NULL,
                handed_over_at timestamptz(6) NULL,
                outcome_note_enc text NULL,
                done_at timestamptz(6) NULL,
                done_by uuid NULL REFERENCES users (id) ON DELETE SET NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT contact_messages_topic_check CHECK (topic IN ('question','complaint','shown_in_video','my_data','other')),
                CONSTRAINT contact_messages_locale_check CHECK (locale IN ('bn','en')),
                CONSTRAINT contact_messages_status_check CHECK (status IN ('open','in_progress','done','spam')),
                CONSTRAINT contact_messages_way_back_check CHECK (phone_enc IS NOT NULL OR email_enc IS NOT NULL),
                CONSTRAINT contact_messages_phone_pair_check CHECK ((phone_enc IS NULL) = (phone_hash IS NULL)),
                CONSTRAINT contact_messages_phone_hash_check CHECK (octet_length(phone_hash) = 32),
                CONSTRAINT contact_messages_done_check CHECK ((status IN ('done','spam')) = (done_at IS NOT NULL)),
                CONSTRAINT contact_messages_note_check CHECK (status NOT IN ('done','spam') OR outcome_note_enc IS NOT NULL),
                CONSTRAINT contact_messages_urgent_seen_check CHECK (urgent_seen_at IS NULL OR (urgent_at IS NOT NULL AND urgent_seen_at >= urgent_at)),
                CONSTRAINT contact_messages_video_check CHECK (video_id IS NULL OR topic = 'shown_in_video')
            );
            CREATE SEQUENCE contact_number_seq OWNED BY contact_messages.number;
            -- Q16: the list of the office by time; how many from this phone today.
            CREATE INDEX contact_messages_status_due_index ON contact_messages (status, place, due_at, id);
            CREATE INDEX contact_messages_phone_hash_index ON contact_messages (phone_hash, created_at DESC);
            CREATE INDEX contact_messages_urgent_index ON contact_messages (urgent_at) WHERE urgent_at IS NOT NULL AND urgent_seen_at IS NULL;
            -- Q: those whose time is over (every night).
            CREATE INDEX contact_messages_done_at_index ON contact_messages (done_at) WHERE done_at IS NOT NULL;
            CREATE INDEX contact_messages_video_id_index ON contact_messages (video_id);
            CREATE INDEX contact_messages_assigned_to_index ON contact_messages (assigned_to);
            CREATE INDEX contact_messages_urgent_seen_by_index ON contact_messages (urgent_seen_by);
            CREATE INDEX contact_messages_done_by_index ON contact_messages (done_by);

            CREATE TABLE alarm_phones (
                phone_hash bytea NOT NULL PRIMARY KEY,
                phone_enc text NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT alarm_phones_phone_hash_check CHECK (octet_length(phone_hash) = 32)
            );
            SQL);
    }

    /** Stops while a row says what the old tables could not hold: nothing is lost silently. */
    public function down(): void
    {
        $this->stopWhen('SELECT nullif(count(*), 0) FROM contact_messages', 'messages of the contact page');
        $this->stopWhen('SELECT nullif(count(*), 0) FROM alarm_phones', 'phones of the alarm at night: take them off first');
        $this->stopWhen(
            "SELECT nullif(count(*), 0) FROM support_tasks WHERE person_id IS NULL OR kind IN ('critical_alert','locked_out','undelivered','danger_message')",
            'tasks without a person, or of a new kind',
        );
        // A code lives ten minutes; one for a number of the alarm is of no use to the old version.
        DB::unprepared("DELETE FROM otp_codes WHERE purpose = 'alarm_phone';
            ALTER TABLE otp_codes DROP CONSTRAINT otp_codes_purpose_check,
                ADD CONSTRAINT otp_codes_purpose_check CHECK (purpose IN (".self::OLD_CODES.'))');

        DB::unprepared(<<<'SQL'
            DROP INDEX message_logs_must_arrive_about_index;
            DROP TABLE contact_messages;
            DROP TABLE alarm_phones;

            ALTER TABLE support_tasks
                DROP CONSTRAINT support_tasks_kind_check, DROP CONSTRAINT support_tasks_whom_check, DROP CONSTRAINT support_tasks_source_pair_check,
                DROP CONSTRAINT support_tasks_source_word_check, DROP CONSTRAINT support_tasks_tries_check, DROP CONSTRAINT support_tasks_done_check,
                DROP CONSTRAINT support_tasks_source_unique,
                DROP COLUMN user_id, DROP COLUMN source_type, DROP COLUMN source_id, DROP COLUMN tries, DROP COLUMN done_at, DROP COLUMN done_by,
                DROP COLUMN late_told_at,
                ALTER COLUMN person_id SET NOT NULL,
                ADD CONSTRAINT support_tasks_kind_check CHECK (kind IN ('care_call','call_back','refund_follow_up','data_request_follow_up'));

            DROP INDEX support_threads_one_open_unique, support_threads_urgent_index, support_threads_quiet_index;
            DROP TRIGGER support_threads_delete_guard ON support_threads;
            ALTER TABLE support_threads
                DROP CONSTRAINT support_threads_last_side_check, DROP CONSTRAINT support_threads_urgent_seen_check, DROP CONSTRAINT support_threads_reopened_check,
                DROP COLUMN urgent_at, DROP COLUMN urgent_seen_at, DROP COLUMN urgent_seen_by, DROP COLUMN last_message_at, DROP COLUMN last_side,
                DROP COLUMN first_reply_at;

            DROP TRIGGER support_messages_append_only ON support_messages;
            CREATE TRIGGER support_messages_append_only BEFORE UPDATE OR DELETE ON support_messages
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            DROP FUNCTION support_messages_guard();
            DROP FUNCTION support_threads_delete_guard();
            DROP FUNCTION support_has_role(uuid, text[]);
            DROP FUNCTION support_case_may_go(text, timestamptz, uuid, uuid, uuid, bytea);
            DROP FUNCTION support_on_hold(uuid, uuid, uuid, bytea);
            SQL);
    }

    /** $sql answers what is in the way, or null. */
    private function stopWhen(string $sql, string $why): void
    {
        $held = DB::scalar($sql);
        if ($held !== null) {
            throw new RuntimeException("migration 015020 stops, nothing was changed: {$why} ({$held})");
        }
    }
};
