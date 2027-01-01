<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * A session of a health worker (plan-WP-24, part 24c): one code opens one session, one patient has one open session whoever helps, whose it
 * is and how long it lasts never changes, and an end is an end. Nothing has written this table before, so `phone_hash` may be NOT NULL at once.
 *
 * The code belongs to the worker who asked for it (`otp_codes.asked_by_user_id`): it opens no session of anybody else.
 *
 * The code is cleared away a day after its end (PruneAuthRecords), so the link to it empties itself and the session stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE otp_codes
                ADD COLUMN asked_by_user_id uuid NULL,
                ADD COLUMN asks_for text NULL, -- what the text of the code said, so what the code is a yes to
                ADD CONSTRAINT otp_codes_asks_for_check CHECK (
                    asks_for IS NULL OR (asks_for IN ('register','family') AND purpose = 'sign_up' AND asked_by_user_id IS NOT NULL)),
                ADD CONSTRAINT otp_codes_asked_by_user_id_foreign FOREIGN KEY (asked_by_user_id) REFERENCES users (id) ON DELETE RESTRICT,
                ADD CONSTRAINT otp_codes_asked_by_check CHECK (
                    purpose = 'sign_up' OR (purpose IN ('assist_session','consent_proof')) = (asked_by_user_id IS NOT NULL));
            CREATE INDEX otp_codes_asked_by_user_id_index ON otp_codes (asked_by_user_id) WHERE asked_by_user_id IS NOT NULL;

            ALTER TABLE assist_sessions
                ADD COLUMN phone_hash bytea NOT NULL,
                ADD COLUMN code_id uuid NULL,
                ADD COLUMN closed_by text NULL,
                ADD CONSTRAINT assist_sessions_code_id_foreign FOREIGN KEY (code_id) REFERENCES otp_codes (id) ON DELETE SET NULL,
                ADD CONSTRAINT assist_sessions_code_id_unique UNIQUE (code_id),
                ADD CONSTRAINT assist_sessions_phone_hash_check CHECK (octet_length(phone_hash) = 32),
                ADD CONSTRAINT assist_sessions_closed_by_check CHECK (closed_by IN ('worker','patient','consult','time','newer')),
                ADD CONSTRAINT assist_sessions_stopped_check CHECK (
                    (status = 'open') = (closed_at IS NULL) AND (closed_at IS NULL) = (closed_by IS NULL)
                    AND (status = 'expired') = (coalesce(closed_by, '') = 'time')),
                ADD CONSTRAINT assist_sessions_times_check CHECK (expires_at > created_at);

            DROP INDEX assist_sessions_one_open_unique;
            CREATE UNIQUE INDEX assist_sessions_one_open_unique ON assist_sessions (person_id) WHERE status = 'open';
            -- Q: my own sessions, the newest first.
            CREATE INDEX assist_sessions_worker_index ON assist_sessions (health_worker_user_id, created_at DESC, id DESC);
            -- Q: the open sessions whose time is over.
            CREATE INDEX assist_sessions_ends_index ON assist_sessions (expires_at) WHERE status = 'open';

            CREATE OR REPLACE FUNCTION assist_sessions_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NOT EXISTS (SELECT 1 FROM users w WHERE w.id = NEW.health_worker_user_id AND w.account_kind = 'staff') THEN
                        RAISE EXCEPTION 'assist session %: only a login of our staff helps a patient', NEW.id USING ERRCODE = 'restrict_violation';
                    END IF;
                    IF EXISTS (SELECT 1 FROM persons p JOIN users u ON u.id = p.user_id JOIN users w ON w.id = NEW.health_worker_user_id
                               WHERE p.id = NEW.person_id AND (u.id = w.id OR u.phone_hash = w.phone_hash)) THEN
                        RAISE EXCEPTION 'assist session %: nobody opens a session with themselves', NEW.id USING ERRCODE = 'restrict_violation';
                    END IF;
                    IF (NEW.opened_by = 'lookup_code' OR NEW.code_id IS NOT NULL) AND NOT EXISTS (
                        SELECT 1 FROM otp_codes c WHERE c.id = NEW.code_id AND c.phone_hash = NEW.phone_hash AND c.consumed_at IS NOT NULL
                          AND c.asked_by_user_id = NEW.health_worker_user_id
                          AND (c.purpose = 'assist_session' OR (NEW.opened_by = 'registered_here' AND c.purpose = 'sign_up'))) THEN
                        RAISE EXCEPTION 'assist session %: the code that opens it is not the one of this number', NEW.id USING ERRCODE = 'restrict_violation';
                    END IF;
                ELSE
                    -- An ended session only loses the link to a code that is cleared away.
                    IF OLD.status <> 'open' AND to_jsonb(NEW) - 'updated_at' - 'code_id' IS DISTINCT FROM to_jsonb(OLD) - 'updated_at' - 'code_id' THEN
                        RAISE EXCEPTION 'assist session %: it has ended and stays so', OLD.id USING ERRCODE = 'restrict_violation';
                    END IF;
                    IF (NEW.id, NEW.health_worker_user_id, NEW.person_id, NEW.phone_hash, NEW.opened_by, NEW.expires_at, NEW.created_at)
                           IS DISTINCT FROM (OLD.id, OLD.health_worker_user_id, OLD.person_id, OLD.phone_hash, OLD.opened_by, OLD.expires_at, OLD.created_at)
                       OR NEW.code_verified_at IS DISTINCT FROM OLD.code_verified_at
                       OR (NEW.code_id IS NOT NULL AND NEW.code_id IS DISTINCT FROM OLD.code_id) THEN
                        RAISE EXCEPTION 'assist session %: whose it is, how it was opened and how long it lasts never change', OLD.id USING ERRCODE = 'restrict_violation';
                    END IF;
                    IF (OLD.booking_id IS NOT NULL AND NEW.booking_id IS DISTINCT FROM OLD.booking_id)
                       OR (OLD.consult_id IS NOT NULL AND NEW.consult_id IS DISTINCT FROM OLD.consult_id) THEN
                        RAISE EXCEPTION 'assist session %: its booking and its consult are set once', OLD.id USING ERRCODE = 'restrict_violation';
                    END IF;
                END IF;
                IF (NEW.booking_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM bookings b WHERE b.id = NEW.booking_id AND b.person_id = NEW.person_id))
                   OR (NEW.consult_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM consults c WHERE c.id = NEW.consult_id AND c.person_id = NEW.person_id)) THEN
                    RAISE EXCEPTION 'assist session %: its booking and its consult belong to its patient', NEW.id USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER assist_sessions_guard BEFORE INSERT OR UPDATE ON assist_sessions
                FOR EACH ROW EXECUTE FUNCTION assist_sessions_guard();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER assist_sessions_guard ON assist_sessions;
            DROP FUNCTION assist_sessions_guard();
            DROP INDEX assist_sessions_ends_index;
            DROP INDEX assist_sessions_worker_index;
            DROP INDEX assist_sessions_one_open_unique;
            CREATE UNIQUE INDEX assist_sessions_one_open_unique ON assist_sessions (health_worker_user_id, person_id) WHERE status = 'open';
            ALTER TABLE assist_sessions
                DROP CONSTRAINT assist_sessions_times_check,
                DROP CONSTRAINT assist_sessions_stopped_check,
                DROP CONSTRAINT assist_sessions_closed_by_check,
                DROP CONSTRAINT assist_sessions_phone_hash_check,
                DROP CONSTRAINT assist_sessions_code_id_unique,
                DROP CONSTRAINT assist_sessions_code_id_foreign,
                DROP COLUMN closed_by,
                DROP COLUMN code_id,
                DROP COLUMN phone_hash;
            ALTER TABLE otp_codes
                DROP CONSTRAINT otp_codes_asks_for_check,
                DROP COLUMN asks_for,
                DROP CONSTRAINT otp_codes_asked_by_check,
                DROP CONSTRAINT otp_codes_asked_by_user_id_foreign,
                DROP COLUMN asked_by_user_id;
            SQL);
    }
};
