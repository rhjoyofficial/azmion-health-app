<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * plan-WP-08 decisions 17 and 21: where a grant comes from. A caregiver's grant and a family share to the same user are
 * two rows with two lives: ending the link must not end the share, and leaving the family must not end the link.
 *
 * - scope gains `recordings` (spec/05 "value to add in 02"); the nine scopes on main at a04e5b0 stay.
 * - source (family_share, caregiver_link, doctor_share) and caregiver_link_id, filled for existing rows (doctor_share
 *   for doctor grantees, family_share otherwise); a caregiver grant names its link and only it does; a doctor share
 *   is exactly a doctor grantee.
 * - One live row per (person, grantee, source, scope, item): a re-share after an expiry first revokes the old row.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE access_grants
                DROP CONSTRAINT access_grants_scope_check,
                ADD CONSTRAINT access_grants_scope_check CHECK (scope IN ('profile','bookings','consults','prescriptions',
                    'vault_all','vault_item','payments','act_for','consult_on_behalf','recordings')),
                ADD COLUMN source text NULL,
                ADD COLUMN caregiver_link_id uuid NULL REFERENCES caregiver_links (id) ON DELETE RESTRICT;
            UPDATE access_grants SET source = CASE WHEN grantee_type = 'doctor' THEN 'doctor_share' ELSE 'family_share' END;
            ALTER TABLE access_grants
                ALTER COLUMN source SET NOT NULL,
                ADD CONSTRAINT access_grants_source_check CHECK (source IN ('family_share','caregiver_link','doctor_share')),
                ADD CONSTRAINT access_grants_caregiver_link_check CHECK ((source = 'caregiver_link') = (caregiver_link_id IS NOT NULL)),
                ADD CONSTRAINT access_grants_doctor_share_check CHECK ((source = 'doctor_share') = (grantee_type = 'doctor'));
            CREATE INDEX access_grants_caregiver_link_id_index ON access_grants (caregiver_link_id);
            CREATE UNIQUE INDEX access_grants_live_scope_unique ON access_grants
                (person_id, grantee_type, grantee_id, source, scope, item_id) NULLS NOT DISTINCT
                WHERE revoked_at IS NULL;
            SQL);
    }

    public function down(): void
    {
        // Rows of the scope this migration added cannot meet the main a04e5b0 list: they go, with their data.
        DB::unprepared(<<<'SQL'
            DROP INDEX IF EXISTS access_grants_live_scope_unique;
            DROP INDEX IF EXISTS access_grants_caregiver_link_id_index;
            DELETE FROM access_grants WHERE scope = 'recordings';
            ALTER TABLE access_grants
                DROP CONSTRAINT IF EXISTS access_grants_doctor_share_check,
                DROP CONSTRAINT IF EXISTS access_grants_caregiver_link_check,
                DROP CONSTRAINT IF EXISTS access_grants_source_check,
                DROP COLUMN IF EXISTS caregiver_link_id,
                DROP COLUMN IF EXISTS source,
                DROP CONSTRAINT access_grants_scope_check,
                ADD CONSTRAINT access_grants_scope_check CHECK (scope IN ('profile','bookings','consults','prescriptions',
                    'vault_all','vault_item','payments','act_for','consult_on_behalf'));
            SQL);
    }
};
