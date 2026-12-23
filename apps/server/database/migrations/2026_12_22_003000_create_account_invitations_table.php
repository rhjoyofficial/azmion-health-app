<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * plan-WP-08 decision 14: ONE invitation table for the three kinds (a family adult, a caregiver, the own-account move
 * of a dependant). It comes first of the WP-08 migrations because the member limit of 003010 counts the pending
 * family_adult rows here, and a partial rollback must never leave a function that reads a missing table (R29).
 *
 * - The SMS names nobody; the invitee proves the SIM by signing in and, for family_adult and caregiver, the person by
 *   the 6-digit code the inviter passes on by voice. invite_code_hash is the keyed HMAC of (invitation id, code) from
 *   App\Core\Crypto\InviteCodeMac: 32 raw bytes, so bytea like every blind index (SchemaConventionsTest; departure
 *   W8S1-2 from the plan's "text").
 * - Expiry is read at read time; the UNIQUEs are keyed on status, so CreateInvitation first moves an expired pending
 *   row of the same target to `expired` in its own transaction.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE account_invitations (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                kind text NOT NULL,
                phone_hash bytea NOT NULL,
                phone_last3 text NOT NULL,
                family_group_id uuid NULL REFERENCES family_groups (id) ON DELETE RESTRICT,
                person_id uuid NULL REFERENCES persons (id) ON DELETE RESTRICT,
                relationship text NULL,
                scopes text[] NULL,
                link_valid_until timestamptz(6) NULL,
                invite_code_hash bytea NULL,
                code_attempts smallint NOT NULL DEFAULT 0,
                sms_sent_at timestamptz(6) NULL,
                invited_by uuid NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
                status text NOT NULL DEFAULT 'pending',
                expires_at timestamptz(6) NOT NULL,
                responded_at timestamptz(6) NULL,
                accepted_user_id uuid NULL REFERENCES users (id) ON DELETE RESTRICT,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT account_invitations_kind_check CHECK (kind IN ('family_adult','caregiver','own_account')),
                CONSTRAINT account_invitations_status_check CHECK (status IN ('pending','accepted','declined','cancelled','expired','void')),
                CONSTRAINT account_invitations_phone_hash_check CHECK (octet_length(phone_hash) = 32),
                CONSTRAINT account_invitations_phone_last3_check CHECK (phone_last3 ~ '^[0-9]{3}$'),
                CONSTRAINT account_invitations_invite_code_hash_check CHECK (invite_code_hash IS NULL OR octet_length(invite_code_hash) = 32),
                CONSTRAINT account_invitations_code_attempts_check CHECK (code_attempts >= 0),
                CONSTRAINT account_invitations_relationship_check CHECK (relationship IS NULL OR relationship IN
                    ('son','daughter','father','mother','grandparent','grandchild','spouse','sibling','other')),
                CONSTRAINT account_invitations_scopes_check CHECK (scopes IS NULL OR scopes <@ ARRAY['bookings','consults',
                    'consult_on_behalf','prescriptions','vault_all','payments','act_for','recordings']::text[]),
                -- Which columns each kind needs; written with IS NOT NULL, never by comparing nullable columns.
                CONSTRAINT account_invitations_family_adult_check CHECK (kind <> 'family_adult' OR (family_group_id IS NOT NULL
                    AND person_id IS NULL AND invite_code_hash IS NOT NULL AND scopes IS NULL AND link_valid_until IS NULL)),
                CONSTRAINT account_invitations_caregiver_check CHECK (kind <> 'caregiver' OR (person_id IS NOT NULL
                    AND family_group_id IS NULL AND invite_code_hash IS NOT NULL AND scopes IS NOT NULL)),
                CONSTRAINT account_invitations_own_account_check CHECK (kind <> 'own_account' OR (family_group_id IS NOT NULL
                    AND person_id IS NOT NULL AND invite_code_hash IS NULL AND scopes IS NULL AND link_valid_until IS NULL)),
                CONSTRAINT account_invitations_responded_check CHECK (status NOT IN ('accepted','declined') OR responded_at IS NOT NULL),
                CONSTRAINT account_invitations_accepted_user_check CHECK ((status = 'accepted') = (accepted_user_id IS NOT NULL))
            );

            -- One open invitation per target: a phone for a family or a cared-for person, and one pending move per dependant
            -- whatever the phone (two moves to two phones would let the second accept overwrite persons.user_id).
            CREATE UNIQUE INDEX account_invitations_open_unique ON account_invitations
                (kind, phone_hash, coalesce(family_group_id, person_id))
                WHERE status = 'pending' AND kind IN ('family_adult','caregiver');
            CREATE UNIQUE INDEX account_invitations_own_account_unique ON account_invitations (person_id)
                WHERE kind = 'own_account' AND status = 'pending';
            -- Q: my invitations (the signed-in invitee's phone).
            CREATE INDEX account_invitations_phone_pending_index ON account_invitations (phone_hash) WHERE status = 'pending';
            -- Q: ExpireInvitationsJob.
            CREATE INDEX account_invitations_expires_pending_index ON account_invitations (expires_at) WHERE status = 'pending';
            -- Q: the member limit counted on every member write of a group (003010).
            CREATE INDEX account_invitations_family_group_pending_index ON account_invitations (family_group_id) WHERE status = 'pending';
            -- Q: the inviter's list. FK indexes.
            CREATE INDEX account_invitations_invited_by_index ON account_invitations (invited_by);
            CREATE INDEX account_invitations_family_group_id_index ON account_invitations (family_group_id);
            CREATE INDEX account_invitations_person_id_index ON account_invitations (person_id);
            CREATE INDEX account_invitations_accepted_user_id_index ON account_invitations (accepted_user_id);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS account_invitations');
    }
};
