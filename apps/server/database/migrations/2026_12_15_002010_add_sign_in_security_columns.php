<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Sign-in security columns (plan-WP-07): every one is a named departure in SpecColumnsTest.
 * - users: the durable PIN lock (decision 12): locked until, forced reset, last change and last reset.
 * - user_two_factor: TOTP enrolment waiting for its first code (pending_secret_enc), the last accepted time step for
 *   replay protection in the database (totp_last_step, decision 13), when the method was confirmed, and the
 *   admin-opened enrolment window (enrol_until + enrol_opened_by, R7; 24 hours, single use).
 * - device_sessions: the server-issued trust token hash (decision 21), the last code + second step on the device
 *   (second_step_at, decision 22), the last step-up (step_up_at, decision 25) and the sign-out or idle end that
 *   keeps the trust (ended_at, R4).
 * - phone_change_requests: completed moves by old number, for the number reuse block (decision 38).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE users
                ADD COLUMN pin_locked_until timestamptz(6) NULL,
                ADD COLUMN pin_reset_required boolean NOT NULL DEFAULT false,
                ADD COLUMN pin_changed_at timestamptz(6) NULL,
                ADD COLUMN pin_reset_at timestamptz(6) NULL;

            ALTER TABLE user_two_factor
                ADD COLUMN pending_secret_enc text NULL,
                ADD COLUMN totp_last_step bigint NULL,
                ADD COLUMN confirmed_at timestamptz(6) NULL,
                ADD COLUMN enrol_until timestamptz(6) NULL,
                ADD COLUMN enrol_opened_by uuid NULL REFERENCES users (id), -- users are tombstoned, never deleted
                ADD CONSTRAINT user_two_factor_totp_last_step_check CHECK (totp_last_step IS NULL OR totp_last_step >= 0),
                -- An enrolment window always names the admin who opened it (R7), and is cleared as a pair.
                ADD CONSTRAINT user_two_factor_enrol_window_check CHECK ((enrol_until IS NULL) = (enrol_opened_by IS NULL));
            CREATE INDEX user_two_factor_enrol_opened_by_index ON user_two_factor (enrol_opened_by);

            ALTER TABLE device_sessions
                ADD COLUMN trust_token_hash bytea NULL,
                ADD COLUMN second_step_at timestamptz(6) NULL,
                ADD COLUMN step_up_at timestamptz(6) NULL,
                ADD COLUMN ended_at timestamptz(6) NULL,
                ADD CONSTRAINT device_sessions_trust_token_hash_check CHECK (trust_token_hash IS NULL OR octet_length(trust_token_hash) = 32);
            -- Q: "is this a known device of this user?" (decision 21): the presented token's SHA-256.
            CREATE UNIQUE INDEX device_sessions_trust_token_hash_unique ON device_sessions (trust_token_hash);

            -- Q: may this freed number sign up again yet (accounts.number_reuse_block_days, decision 38)?
            CREATE INDEX phone_change_requests_reuse_block_index ON phone_change_requests (old_phone_hash, completed_at)
                WHERE status = 'completed';
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP INDEX IF EXISTS phone_change_requests_reuse_block_index;
            DROP INDEX IF EXISTS device_sessions_trust_token_hash_unique;
            ALTER TABLE device_sessions
                DROP CONSTRAINT device_sessions_trust_token_hash_check,
                DROP COLUMN trust_token_hash, DROP COLUMN second_step_at, DROP COLUMN step_up_at, DROP COLUMN ended_at;
            DROP INDEX IF EXISTS user_two_factor_enrol_opened_by_index;
            ALTER TABLE user_two_factor
                DROP CONSTRAINT user_two_factor_enrol_window_check,
                DROP CONSTRAINT user_two_factor_totp_last_step_check,
                DROP COLUMN pending_secret_enc, DROP COLUMN totp_last_step, DROP COLUMN confirmed_at,
                DROP COLUMN enrol_until, DROP COLUMN enrol_opened_by;
            ALTER TABLE users
                DROP COLUMN pin_locked_until, DROP COLUMN pin_reset_required, DROP COLUMN pin_changed_at, DROP COLUMN pin_reset_at;
            SQL);
    }
};
