<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * auth_events (plan-WP-07 decision 12, R26): the durable record behind the PIN and second-step locks, so a lock
 * survives a server restart and a cache flush. Not in spec/02 (CR list).
 * - Append-only for UPDATE (core_refuse_change). DELETE stays open for the retention job only
 *   (PruneAuthRecords, retention.auth_events.days); no route deletes.
 * - user_id is NULL only for an event before any account exists (code_voided), which then names the phone hash.
 * - ip keeps only the network prefix: /24 for IPv4, /48 for IPv6 (spec/03 8.6: no full address in a security log).
 * - device_session_id has no FK: device sessions are pruned while these rows stay, and a SET NULL would be an UPDATE.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE auth_events (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                user_id uuid NULL REFERENCES users (id),
                phone_hash bytea NULL,
                event text NOT NULL,
                factor text NULL,
                device_session_id uuid NULL,
                ip inet NULL,
                occurred_at timestamptz(6) NOT NULL DEFAULT now(),
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT auth_events_event_check CHECK (event IN ('pin_failed','totp_failed','recovery_failed','pin_locked',
                    'pin_reset','two_step_off','two_step_on','new_device','device_revoked','phone_changed','account_locked',
                    'code_voided','pin_ok','second_step_ok')),
                CONSTRAINT auth_events_factor_check CHECK (factor IS NULL OR factor IN ('pin','totp','recovery','code')),
                CONSTRAINT auth_events_phone_hash_check CHECK (phone_hash IS NULL OR octet_length(phone_hash) = 32),
                CONSTRAINT auth_events_subject_check CHECK (user_id IS NOT NULL OR phone_hash IS NOT NULL),
                CONSTRAINT auth_events_ip_check CHECK (ip IS NULL OR (
                    masklen(ip) = CASE family(ip) WHEN 4 THEN 24 ELSE 48 END AND ip = network(ip)
                ))
            );
            -- Q: failures of one user since the last success or lock (decision 12, R26); also serves the user_id FK.
            CREATE INDEX auth_events_user_event_index ON auth_events (user_id, event, occurred_at DESC);
            -- Q: events before an account exists (code_voided by phone).
            CREATE INDEX auth_events_phone_hash_index ON auth_events (phone_hash, occurred_at DESC) WHERE phone_hash IS NOT NULL;
            -- Q: PruneAuthRecords by age.
            CREATE INDEX auth_events_occurred_at_index ON auth_events (occurred_at);

            CREATE TRIGGER auth_events_append_only BEFORE UPDATE ON auth_events
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS auth_events');
    }
};
