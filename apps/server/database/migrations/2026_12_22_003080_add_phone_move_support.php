<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * plan-WP-08 decision 37: the support-checked number move after a lost SIM, and the guest's own code and ticket.
 *
 * - phone_change_requests: the new number (encrypted, cleared at completion or refusal), the approver, the two match
 *   results of the typed name and birth date (never the typed values), the owner's objection. Two different people
 *   decide, as a CHECK that cannot pass on NULL; a support move reaches `completed` only from `verified`; one open
 *   support request per user and per new number; the queue index over pending and verified. The status and method
 *   CHECKs are not rebuilt (on main: pending, verified, rejected, completed; old_and_new_codes, support_check).
 *   After review RW8D2: a checked move carries its time (L-7) and what the calls to both numbers gave (H-3), and the row
 *   says when the owner was warned on the old number (M-2: the wait counts from it)
 *   and when staff refused it, so a refusal and any other closing are not one (M-1).
 *   It counts the tries of the same number (L-1), the other numbers that claim the same account (M-4) and the other
 *   accounts the same number was sent for (L-1). It keeps the hours it waits, as the setting was when it was opened (L-6).
 * - phone_change_evidence: the re-encoded ID photo of a guest request, written on both branches (request_id NULL at
 *   first, so the answer never depends on a match).
 * - auth_tickets: kinds move_objection (the owner's link in the SMS to the old number) and phone_move (the guest's
 *   ticket, the second kind without a user); the five kinds on main at a04e5b0 stay (freeze is WP-07's freeze link).
 * - otp_codes: the server-only purpose phone_move_new; the ten purposes on main at a04e5b0 stay.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE phone_change_requests
                ADD COLUMN new_phone_enc text NULL,
                ADD COLUMN approved_by uuid NULL REFERENCES users (id) ON DELETE RESTRICT,
                ADD COLUMN approved_at timestamptz(6) NULL,
                ADD COLUMN name_matched boolean NULL,
                ADD COLUMN birth_date_matched boolean NULL,
                ADD COLUMN objected_at timestamptz(6) NULL,
                ADD COLUMN refused_at timestamptz(6) NULL,
                ADD COLUMN owner_warned_at timestamptz(6) NULL,
                ADD COLUMN checked_at timestamptz(6) NULL,
                ADD COLUMN face_matched boolean NULL,
                ADD COLUMN old_number_answer text NULL,
                ADD COLUMN tries integer NOT NULL DEFAULT 1,
                ADD COLUMN other_claims integer NOT NULL DEFAULT 0,
                ADD COLUMN other_accounts integer NOT NULL DEFAULT 0,
                ADD COLUMN wait_hours integer NULL,
                ADD COLUMN returns boolean NOT NULL DEFAULT false,
                ADD CONSTRAINT phone_change_requests_returns_check CHECK (NOT returns OR (method = 'support_check' AND old_phone_hash <> new_phone_hash)),
                ADD CONSTRAINT phone_change_requests_support_match_check CHECK (method <> 'support_check'
                    OR (name_matched IS NOT NULL AND birth_date_matched IS NOT NULL)),
                ADD CONSTRAINT phone_change_requests_two_person_check CHECK (status <> 'completed' OR method <> 'support_check'
                    OR (checked_by IS NOT NULL AND approved_by IS NOT NULL AND approved_by <> checked_by)),
                ADD CONSTRAINT phone_change_requests_old_number_answer_check CHECK (old_number_answer IN ('knows','does_not_know','no_answer')),
                ADD CONSTRAINT phone_change_requests_wait_hours_check CHECK ((method <> 'support_check' OR wait_hours IS NOT NULL) AND (wait_hours IS NULL OR wait_hours BETWEEN 0 AND 72)),
                ADD CONSTRAINT phone_change_requests_counts_check CHECK (tries >= 1 AND other_claims >= 0 AND other_accounts >= 0),
                ADD CONSTRAINT phone_change_requests_calls_check CHECK (method <> 'support_check' OR status NOT IN ('verified','completed')
                    OR (checked_at IS NOT NULL AND face_matched IS TRUE AND old_number_answer IS NOT NULL AND (returns OR old_number_answer <> 'does_not_know')));
            CREATE INDEX phone_change_requests_approved_by_index ON phone_change_requests (approved_by);
            CREATE UNIQUE INDEX phone_change_requests_support_user_unique ON phone_change_requests (user_id)
                WHERE method = 'support_check' AND status IN ('pending','verified');
            CREATE UNIQUE INDEX phone_change_requests_support_new_phone_unique ON phone_change_requests (new_phone_hash)
                WHERE method = 'support_check' AND status IN ('pending','verified');
            -- Q: the support queue lists pending and verified moves, oldest first.
            CREATE INDEX phone_change_requests_support_queue_index ON phone_change_requests (status, created_at)
                WHERE method = 'support_check' AND status IN ('pending','verified');

            CREATE OR REPLACE FUNCTION phone_change_requests_support_transition() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.method = 'support_check' AND NEW.status = 'completed' AND OLD.status <> 'completed' AND OLD.status <> 'verified' THEN
                    RAISE EXCEPTION 'support number move % can complete only from verified, not from % (phone_change_requests_support_transition)', OLD.id, OLD.status
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER phone_change_requests_support_transition BEFORE UPDATE OF status ON phone_change_requests
                FOR EACH ROW EXECUTE FUNCTION phone_change_requests_support_transition();

            CREATE TABLE phone_change_evidence (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                request_id uuid NULL REFERENCES phone_change_requests (id) ON DELETE RESTRICT,
                file_id uuid NOT NULL REFERENCES files (id) ON DELETE RESTRICT,
                kind text NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT phone_change_evidence_kind_check CHECK (kind IN ('nid_photo','birth_certificate')),
                CONSTRAINT phone_change_evidence_file_id_unique UNIQUE (file_id)
            );
            CREATE INDEX phone_change_evidence_request_id_index ON phone_change_evidence (request_id);
            -- Q: PurgePhoneMoveEvidenceJob (orphan evidence by age).
            CREATE INDEX phone_change_evidence_orphan_index ON phone_change_evidence (created_at) WHERE request_id IS NULL;

            ALTER TABLE auth_tickets
                DROP CONSTRAINT auth_tickets_kind_check,
                ADD CONSTRAINT auth_tickets_kind_check CHECK (kind IN ('sign_up','second_step','pin_reset','phone_change','freeze',
                    'move_objection','phone_move')),
                DROP CONSTRAINT auth_tickets_user_check,
                ADD CONSTRAINT auth_tickets_user_check CHECK ((kind IN ('sign_up','phone_move')) = (user_id IS NULL));

            ALTER TABLE otp_codes
                DROP CONSTRAINT otp_codes_purpose_check,
                ADD CONSTRAINT otp_codes_purpose_check CHECK (purpose IN ('sign_up','sign_in','staff_sign_in','new_device',
                    'pin_reset','phone_change_old','phone_change_new','caregiver_invite','consent_proof','assist_session',
                    'phone_move_new'));

            -- The way back after a wrong move: the number whose link locked the account, and may come back to it.
            ALTER TABLE users
                ADD COLUMN frozen_phone_hash bytea NULL,
                ADD CONSTRAINT users_frozen_phone_locked_check CHECK (frozen_phone_hash IS NULL OR status = 'locked'),
                ADD CONSTRAINT users_frozen_phone_hash_check CHECK (frozen_phone_hash IS NULL OR octet_length(frozen_phone_hash) = 32);
            -- Q: every submit of a lost-number request looks for a locked account that left the proven number.
            CREATE INDEX users_frozen_phone_hash_index ON users (frozen_phone_hash) WHERE frozen_phone_hash IS NOT NULL;

            ALTER TABLE auth_events
                DROP CONSTRAINT auth_events_event_check,
                ADD CONSTRAINT auth_events_event_check CHECK (event IN ('pin_failed','totp_failed','recovery_failed','pin_locked',
                    'pin_reset','two_step_off','two_step_on','new_device','device_revoked','phone_changed','account_locked',
                    'code_voided','pin_ok','second_step_ok','frozen_by_link','frozen_by_admin','number_returned'));
            SQL);
    }

    public function down(): void
    {
        // Tickets and codes of the values this migration added cannot meet the main a04e5b0 lists: they go first.
        DB::unprepared(<<<'SQL'
            DELETE FROM auth_events WHERE event IN ('frozen_by_link','frozen_by_admin','number_returned');
            ALTER TABLE auth_events
                DROP CONSTRAINT auth_events_event_check,
                ADD CONSTRAINT auth_events_event_check CHECK (event IN ('pin_failed','totp_failed','recovery_failed','pin_locked',
                    'pin_reset','two_step_off','two_step_on','new_device','device_revoked','phone_changed','account_locked',
                    'code_voided','pin_ok','second_step_ok'));
            DROP INDEX IF EXISTS users_frozen_phone_hash_index;
            ALTER TABLE users
                DROP CONSTRAINT IF EXISTS users_frozen_phone_hash_check,
                DROP CONSTRAINT IF EXISTS users_frozen_phone_locked_check,
                DROP COLUMN IF EXISTS frozen_phone_hash;

            DELETE FROM otp_codes WHERE purpose = 'phone_move_new';
            ALTER TABLE otp_codes
                DROP CONSTRAINT otp_codes_purpose_check,
                ADD CONSTRAINT otp_codes_purpose_check CHECK (purpose IN ('sign_up','sign_in','staff_sign_in','new_device',
                    'pin_reset','phone_change_old','phone_change_new','caregiver_invite','consent_proof','assist_session'));
            DELETE FROM auth_tickets WHERE kind IN ('move_objection','phone_move');
            ALTER TABLE auth_tickets
                DROP CONSTRAINT auth_tickets_user_check,
                ADD CONSTRAINT auth_tickets_user_check CHECK ((kind = 'sign_up') = (user_id IS NULL)),
                DROP CONSTRAINT auth_tickets_kind_check,
                ADD CONSTRAINT auth_tickets_kind_check CHECK (kind IN ('sign_up','second_step','pin_reset','phone_change','freeze'));

            DROP TABLE IF EXISTS phone_change_evidence;
            DROP TRIGGER IF EXISTS phone_change_requests_support_transition ON phone_change_requests;
            DROP FUNCTION IF EXISTS phone_change_requests_support_transition();
            DROP INDEX IF EXISTS phone_change_requests_support_queue_index;
            DROP INDEX IF EXISTS phone_change_requests_support_new_phone_unique;
            DROP INDEX IF EXISTS phone_change_requests_support_user_unique;
            DROP INDEX IF EXISTS phone_change_requests_approved_by_index;
            ALTER TABLE phone_change_requests
                DROP CONSTRAINT IF EXISTS phone_change_requests_calls_check,
                DROP CONSTRAINT IF EXISTS phone_change_requests_returns_check,
                DROP CONSTRAINT IF EXISTS phone_change_requests_counts_check,
                DROP CONSTRAINT IF EXISTS phone_change_requests_wait_hours_check,
                DROP CONSTRAINT IF EXISTS phone_change_requests_old_number_answer_check,
                DROP CONSTRAINT IF EXISTS phone_change_requests_two_person_check,
                DROP CONSTRAINT IF EXISTS phone_change_requests_support_match_check,
                DROP COLUMN IF EXISTS returns,
                DROP COLUMN IF EXISTS wait_hours,
                DROP COLUMN IF EXISTS other_accounts,
                DROP COLUMN IF EXISTS other_claims,
                DROP COLUMN IF EXISTS tries,
                DROP COLUMN IF EXISTS old_number_answer,
                DROP COLUMN IF EXISTS face_matched,
                DROP COLUMN IF EXISTS checked_at,
                DROP COLUMN IF EXISTS owner_warned_at,
                DROP COLUMN IF EXISTS refused_at,
                DROP COLUMN IF EXISTS objected_at,
                DROP COLUMN IF EXISTS birth_date_matched,
                DROP COLUMN IF EXISTS name_matched,
                DROP COLUMN IF EXISTS approved_at,
                DROP COLUMN IF EXISTS approved_by,
                DROP COLUMN IF EXISTS new_phone_enc;
            SQL);
    }
};
