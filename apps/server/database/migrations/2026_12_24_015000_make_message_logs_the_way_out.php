<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * One way out for SMS and mail (plan-WP-15 "Database first", 015000; decisions 1, 2, 4, 6, 7 and 9).
 *
 * A row of message_logs is written first, then it is sent: the row is the order, the state and the proof in one.
 * - States: queued and waiting (until due_at) are open; sending = a worker has taken it; sent, delivered, logged (practice
 *   only), failed, unknown (nobody can say whether it went out) and skipped (we did not send it) are ends. The guard lets
 *   them move one way. An unknown message is never sent again, except once in the pots urgent, critical and night_alarm.
 * - provider is the name of the service that took the message. The database keeps no list of companies: it asks for the form
 *   of the name, and that a mail service (log_only, smtp, or a name that begins with mail_) never stands on an SMS or the
 *   other way round. Empty until the row is taken, fixed while it is sending and later.
 * - to_hash and to_masked are empty while a row to a login waits: the number is read when it leaves. A row to a number that is
 *   no login (the old number, an invited one) keeps it sealed in to_enc, only until it has ended.
 * - circle: who is asked again when the row leaves (decision 9). about_*: what it is about, for "is it still true".
 * - No foreign keys on user_id, person_id and notification_id: a row outlives its login for its 30 days, and notifications is
 *   partitioned.
 * - What a message is never changes; an erasure may only empty it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE message_logs
                ADD COLUMN pot text NOT NULL DEFAULT 'normal',
                ADD COLUMN circle text NOT NULL DEFAULT 'login',
                ADD COLUMN user_id uuid NULL,
                ADD COLUMN person_id uuid NULL,
                ADD COLUMN about_type text NULL,
                ADD COLUMN about_id uuid NULL,
                ADD COLUMN once_key text NULL,
                ADD COLUMN notification_id uuid NULL,
                ADD COLUMN notification_at timestamptz(6) NULL,
                ADD COLUMN template_version integer NULL,
                ADD COLUMN to_enc text NULL,
                ADD COLUMN parts smallint NULL,
                ADD COLUMN attempts smallint NOT NULL DEFAULT 0,
                ADD COLUMN again_after_unknown smallint NOT NULL DEFAULT 0,
                ADD COLUMN due_at timestamptz(6) NULL,
                ADD COLUMN valid_until timestamptz(6) NULL,
                ADD COLUMN claimed_at timestamptz(6) NULL,
                ADD COLUMN sent_at timestamptz(6) NULL,
                ADD COLUMN delivered_at timestamptz(6) NULL,
                ADD COLUMN must_arrive boolean NOT NULL DEFAULT false,
                ADD COLUMN followed_up_at timestamptz(6) NULL,
                ADD COLUMN reason text NULL,
                ALTER COLUMN to_hash DROP NOT NULL,
                ALTER COLUMN to_masked DROP NOT NULL,
                ALTER COLUMN body_enc DROP NOT NULL,
                ALTER COLUMN provider DROP NOT NULL,
                DROP CONSTRAINT message_logs_provider_check,
                DROP CONSTRAINT message_logs_provider_fits_channel_check,
                DROP CONSTRAINT message_logs_status_check;

            -- The old rows: they were handed over when they were written, and had no place for a reason.
            UPDATE message_logs SET sent_at = created_at WHERE status = 'sent';
            UPDATE message_logs SET reason = 'not_recorded' WHERE status = 'failed';

            ALTER TABLE message_logs
                ADD CONSTRAINT message_logs_provider_check CHECK (provider ~ '^[a-z0-9_]{2,40}$'),
                ADD CONSTRAINT message_logs_provider_known_check CHECK (provider IS NOT NULL OR status IN ('queued','waiting','skipped')),
                ADD CONSTRAINT message_logs_provider_fits_channel_check CHECK (
                    (channel <> 'sms' OR provider NOT IN ('smtp') AND provider !~ '^mail_')
                    AND (channel <> 'email' OR provider IN ('log_only','smtp') OR provider ~ '^mail_')),
                ADD CONSTRAINT message_logs_status_check CHECK (status IN
                    ('queued','waiting','sending','logged','sent','delivered','failed','unknown','skipped')),
                ADD CONSTRAINT message_logs_pot_check CHECK (pot IN
                    ('code_staff','code_known','code_new','critical','urgent','night_alarm','normal')),
                ADD CONSTRAINT message_logs_circle_check CHECK (circle IN ('login','side','side_payments','payer','critical','number')),
                -- Whoever is still to be written to is asked about the person first. A worker that has it (`sending`) asked already;
                -- an erasure may empty that row, and it can then never wait for another try.
                ADD CONSTRAINT message_logs_circle_person_check CHECK (
                    circle NOT IN ('side','side_payments','critical') OR person_id IS NOT NULL OR status NOT IN ('queued','waiting')),
                ADD CONSTRAINT message_logs_circle_number_check CHECK (circle <> 'number' OR to_hash IS NOT NULL),
                ADD CONSTRAINT message_logs_to_enc_check CHECK (
                    to_enc IS NULL OR (circle = 'number' AND status IN ('queued','waiting','sending','unknown'))),
                ADD CONSTRAINT message_logs_about_pair_check CHECK ((about_type IS NULL) = (about_id IS NULL)),
                ADD CONSTRAINT message_logs_address_check CHECK (to_hash IS NOT NULL OR status IN ('queued','waiting','skipped')),
                ADD CONSTRAINT message_logs_address_pair_check CHECK ((to_hash IS NULL) = (to_masked IS NULL)),
                -- Without a receiver stays only what has ended and is about a person: its reader was erased, the person is under a legal hold.
                ADD CONSTRAINT message_logs_receiver_check CHECK (user_id IS NOT NULL OR to_hash IS NOT NULL OR (status = 'skipped' AND person_id IS NOT NULL)),
                ADD CONSTRAINT message_logs_waiting_check CHECK (status <> 'waiting' OR due_at IS NOT NULL),
                ADD CONSTRAINT message_logs_claimed_check CHECK (status NOT IN ('sending','unknown') OR claimed_at IS NOT NULL),
                ADD CONSTRAINT message_logs_sent_check CHECK (status NOT IN ('sent','delivered') OR sent_at IS NOT NULL),
                ADD CONSTRAINT message_logs_delivered_check CHECK ((status = 'delivered') = (delivered_at IS NOT NULL)),
                ADD CONSTRAINT message_logs_reason_check CHECK (status NOT IN ('skipped','failed') OR reason IS NOT NULL),
                -- A word of ours, never what a service said: that could hold a number or a name.
                ADD CONSTRAINT message_logs_reason_word_check CHECK (reason ~ '^[a-z][a-z_]{2,39}$'),
                -- The template and a keyed hash, never an id or a number in clear (NoticeKeys).
                ADD CONSTRAINT message_logs_once_key_check CHECK (once_key ~ '^[a-z][a-z0-9_.]{2,60}:[0-9a-f]{64}$'),
                ADD CONSTRAINT message_logs_parts_check CHECK (parts BETWEEN 1 AND 10),
                ADD CONSTRAINT message_logs_attempts_check CHECK (attempts BETWEEN 0 AND 20),
                ADD CONSTRAINT message_logs_again_check CHECK (again_after_unknown BETWEEN 0 AND 1),
                ADD CONSTRAINT message_logs_notification_pair_check CHECK ((notification_id IS NULL) = (notification_at IS NULL)),
                ADD CONSTRAINT message_logs_valid_check CHECK (valid_until > created_at);

            CREATE OR REPLACE FUNCTION message_logs_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.status IN ('sent','delivered','failed','unknown') THEN
                        RAISE EXCEPTION 'message: a new row may not start as %', NEW.status USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;

                -- What it is, and to whom. An erasure may empty the second group, nobody may fill it with something else.
                IF NEW.channel IS DISTINCT FROM OLD.channel OR NEW.template_key IS DISTINCT FROM OLD.template_key
                   OR NEW.pot IS DISTINCT FROM OLD.pot OR NEW.circle IS DISTINCT FROM OLD.circle
                   OR NEW.must_arrive IS DISTINCT FROM OLD.must_arrive 
                   OR (NEW.once_key IS NOT NULL AND NEW.once_key IS DISTINCT FROM OLD.once_key)
                   OR (NEW.user_id IS NOT NULL AND NEW.user_id IS DISTINCT FROM OLD.user_id)
                   OR (NEW.person_id IS NOT NULL AND NEW.person_id IS DISTINCT FROM OLD.person_id)
                   OR (NEW.about_type IS NOT NULL AND NEW.about_type IS DISTINCT FROM OLD.about_type)
                   OR (NEW.about_id IS NOT NULL AND NEW.about_id IS DISTINCT FROM OLD.about_id)
                   OR (NEW.notification_id IS NOT NULL AND NEW.notification_id IS DISTINCT FROM OLD.notification_id) THEN
                    RAISE EXCEPTION 'message %: what it is and who gets it never change', OLD.id USING ERRCODE = 'restrict_violation';
                END IF;

                IF OLD.claimed_at IS NOT NULL OR OLD.status NOT IN ('queued','waiting') THEN
                    IF (NEW.to_hash IS DISTINCT FROM OLD.to_hash OR NEW.to_masked IS DISTINCT FROM OLD.to_masked)
                       OR (NEW.to_enc IS NOT NULL AND NEW.to_enc IS DISTINCT FROM OLD.to_enc)
                       OR (NEW.body_enc IS NOT NULL AND NEW.body_enc IS DISTINCT FROM OLD.body_enc) THEN
                        RAISE EXCEPTION 'message %: number and text are fixed once it was taken', OLD.id USING ERRCODE = 'restrict_violation';
                    END IF;
                END IF;

                -- After an unknown end only a ring, a security notice, the night alarm or a dangerous value is tried once more.
                IF OLD.status = 'unknown' AND NEW.status = 'queued' THEN
                    IF OLD.pot NOT IN ('urgent','critical','night_alarm') OR NEW.again_after_unknown <> OLD.again_after_unknown + 1 THEN
                        RAISE EXCEPTION 'message %: nobody knows whether it went out, so it is not sent again', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                ELSIF NEW.again_after_unknown <> OLD.again_after_unknown THEN
                    RAISE EXCEPTION 'message %: the second try is counted only when it is taken', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.status IS DISTINCT FROM OLD.status AND NOT (
                    (OLD.status = 'queued' AND NEW.status IN ('waiting','sending','skipped'))
                    OR (OLD.status = 'waiting' AND NEW.status IN ('sending','skipped'))
                    OR (OLD.status = 'sending' AND NEW.status IN ('waiting','logged','sent','failed','unknown'))
                    OR (OLD.status = 'unknown' AND NEW.status IN ('queued','sent','delivered','failed'))
                    OR (OLD.status = 'sent' AND NEW.status IN ('delivered','failed'))) THEN
                    RAISE EXCEPTION 'message % may not move from % to %', OLD.id, OLD.status, NEW.status USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.status NOT IN ('queued','waiting') AND NEW.provider IS DISTINCT FROM OLD.provider THEN
                    RAISE EXCEPTION 'message %: the service that took it stays on the row', OLD.id USING ERRCODE = 'restrict_violation';
                END IF;

                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER message_logs_guard BEFORE INSERT OR UPDATE ON message_logs
                FOR EACH ROW EXECUTE FUNCTION message_logs_guard();

            -- Q1: what must go out now, what hangs (every minute): only the few open rows.
            CREATE INDEX message_logs_open_index ON message_logs (due_at, created_at) WHERE status IN ('queued','waiting','sending');
            -- Q2: a service names only its own number; two services may use the same one.
            CREATE INDEX message_logs_provider_ref_index ON message_logs (provider, provider_ref) WHERE provider_ref IS NOT NULL;
            -- Q4: the messages of one notice; of one login (switch-off, erasure, limit per hour).
            CREATE INDEX message_logs_notification_index ON message_logs (notification_id) WHERE notification_id IS NOT NULL;
            CREATE INDEX message_logs_user_index ON message_logs (user_id, created_at DESC) WHERE user_id IS NOT NULL;
            -- Q18: what must arrive, has ended without it, and has no task yet (every minute).
            CREATE INDEX message_logs_follow_up_index ON message_logs (created_at)
                WHERE must_arrive AND followed_up_at IS NULL AND status IN ('skipped','failed','unknown');
            SQL);
    }

    /** Stops while a row says what the old table could not hold: nothing is lost silently. */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DO $$
            DECLARE held bigint;
            BEGIN
                SELECT count(*) INTO held FROM message_logs
                 WHERE provider IS NULL OR provider NOT IN ('log_only','mail_catcher','sms_gateway','smtp')
                    OR status NOT IN ('logged','sent','failed') OR to_hash IS NULL OR body_enc IS NULL;
                IF held > 0 THEN
                    RAISE EXCEPTION 'way back refused: % message(s) with a new state, a new service, no number or no text; run messages:run --finish, then wait for their 30 days or go forward', held;
                END IF;
            END $$;

            DROP TRIGGER message_logs_guard ON message_logs;
            DROP FUNCTION message_logs_guard();
            DROP INDEX message_logs_open_index, message_logs_provider_ref_index, message_logs_notification_index,
                message_logs_user_index, message_logs_follow_up_index;
            ALTER TABLE message_logs
                DROP CONSTRAINT message_logs_provider_check, DROP CONSTRAINT message_logs_provider_known_check,
                DROP CONSTRAINT message_logs_provider_fits_channel_check, DROP CONSTRAINT message_logs_status_check,
                DROP CONSTRAINT message_logs_pot_check, DROP CONSTRAINT message_logs_circle_check,
                DROP CONSTRAINT message_logs_circle_person_check, DROP CONSTRAINT message_logs_circle_number_check,
                DROP CONSTRAINT message_logs_to_enc_check, DROP CONSTRAINT message_logs_about_pair_check,
                DROP CONSTRAINT message_logs_address_check, DROP CONSTRAINT message_logs_address_pair_check,
                DROP CONSTRAINT message_logs_receiver_check, DROP CONSTRAINT message_logs_waiting_check,
                DROP CONSTRAINT message_logs_claimed_check, DROP CONSTRAINT message_logs_sent_check,
                DROP CONSTRAINT message_logs_delivered_check, DROP CONSTRAINT message_logs_reason_check,
                DROP CONSTRAINT message_logs_reason_word_check, DROP CONSTRAINT message_logs_once_key_check,
                DROP CONSTRAINT message_logs_parts_check,
                DROP CONSTRAINT message_logs_attempts_check, DROP CONSTRAINT message_logs_again_check,
                DROP CONSTRAINT message_logs_notification_pair_check, DROP CONSTRAINT message_logs_valid_check;
            ALTER TABLE message_logs
                DROP COLUMN pot, DROP COLUMN circle, DROP COLUMN user_id, DROP COLUMN person_id, DROP COLUMN about_type,
                DROP COLUMN about_id, DROP COLUMN once_key, DROP COLUMN notification_id, DROP COLUMN notification_at,
                DROP COLUMN template_version, DROP COLUMN to_enc, DROP COLUMN parts, DROP COLUMN attempts,
                DROP COLUMN again_after_unknown, DROP COLUMN due_at, DROP COLUMN valid_until, DROP COLUMN claimed_at,
                DROP COLUMN sent_at, DROP COLUMN delivered_at, DROP COLUMN must_arrive, DROP COLUMN followed_up_at, DROP COLUMN reason,
                ALTER COLUMN to_hash SET NOT NULL, ALTER COLUMN to_masked SET NOT NULL,
                ALTER COLUMN body_enc SET NOT NULL, ALTER COLUMN provider SET NOT NULL,
                ADD CONSTRAINT message_logs_provider_check CHECK (provider IN ('log_only','mail_catcher','sms_gateway','smtp')),
                ADD CONSTRAINT message_logs_status_check CHECK (status IN ('logged','sent','failed')),
                ADD CONSTRAINT message_logs_provider_fits_channel_check CHECK (
                    (channel = 'sms' AND provider IN ('log_only','sms_gateway'))
                    OR (channel = 'email' AND provider IN ('log_only','mail_catcher','smtp')));
            SQL);
    }
};
