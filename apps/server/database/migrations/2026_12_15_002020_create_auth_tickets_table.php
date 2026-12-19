<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * auth_tickets (plan-WP-07 decision 9, R12, R13): the state between sign-in steps, one mechanism for the web
 * (ticket kept in the session) and the apps (ticket in the JSON body). Not in spec/02 (CR list).
 * - ticket_hash: SHA-256 of 32 random bytes; the ticket itself is never stored.
 * - kind: sign_up, second_step, pin_reset, phone_change, freeze (the single-use "this was not me" link, R12).
 * - A ticket is bound to the surface and account kind it was issued for; a sign-up ticket has no user yet.
 * - expires_at per kind is app logic (R13: otp.valid_minutes, or auth.ticket_minutes renewed up to
 *   auth.ticket_max_minutes counted from created_at); consumed_at makes it single use (conditional UPDATE).
 * - state_enc: encrypted JSON of the step state that must not sit in a session the API does not have (the new
 *   number of a phone move and which of its two codes passed, the account chosen on the admin surface, R24).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE auth_tickets (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                ticket_hash bytea NOT NULL,
                kind text NOT NULL,
                phone_hash bytea NOT NULL,
                user_id uuid NULL REFERENCES users (id) ON DELETE CASCADE,
                account_kind text NOT NULL,
                surface text NOT NULL,
                device_session_id uuid NULL REFERENCES device_sessions (id) ON DELETE CASCADE,
                state_enc text NULL,
                attempts smallint NOT NULL DEFAULT 0,
                expires_at timestamptz(6) NOT NULL,
                consumed_at timestamptz(6) NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT auth_tickets_ticket_hash_check CHECK (octet_length(ticket_hash) = 32),
                CONSTRAINT auth_tickets_phone_hash_check CHECK (octet_length(phone_hash) = 32),
                CONSTRAINT auth_tickets_kind_check CHECK (kind IN ('sign_up','second_step','pin_reset','phone_change','freeze')),
                CONSTRAINT auth_tickets_account_kind_check CHECK (account_kind IN ('patient','doctor','partner','staff')),
                CONSTRAINT auth_tickets_surface_check CHECK (surface IN ('patient_web','console','admin','patient_app','doctor_app')),
                -- A sign-up ticket comes before the account exists; every other kind belongs to one login.
                CONSTRAINT auth_tickets_user_check CHECK ((kind = 'sign_up') = (user_id IS NULL)),
                CONSTRAINT auth_tickets_attempts_check CHECK (attempts >= 0)
            );
            -- Q: find the presented ticket (single lookup by its hash).
            CREATE UNIQUE INDEX auth_tickets_ticket_hash_unique ON auth_tickets (ticket_hash);
            CREATE INDEX auth_tickets_user_id_index ON auth_tickets (user_id);
            CREATE INDEX auth_tickets_device_session_id_index ON auth_tickets (device_session_id);
            -- Q: PruneAuthRecords removes tickets past expiry plus retention.auth_events.days.
            CREATE INDEX auth_tickets_expires_at_index ON auth_tickets (expires_at);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS auth_tickets');
    }
};
