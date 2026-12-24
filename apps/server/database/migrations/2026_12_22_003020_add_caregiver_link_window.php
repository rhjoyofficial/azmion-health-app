<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * plan-WP-08 decisions 21 and 22: a caregiver link may end on a date (valid_until, read at read time; the hourly job
 * only tidies up) and records who ended it. Links are created active at accept (decision 14), so an active link has
 * its accepted_at and a revoked one its revoked_at.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE caregiver_links
                ADD COLUMN valid_until timestamptz(6) NULL,
                ADD COLUMN ended_by uuid NULL REFERENCES users (id) ON DELETE RESTRICT,
                ADD CONSTRAINT caregiver_links_active_accepted_check CHECK (status <> 'active' OR accepted_at IS NOT NULL),
                ADD CONSTRAINT caregiver_links_revoked_check CHECK (status <> 'revoked' OR revoked_at IS NOT NULL),
                ADD CONSTRAINT caregiver_links_window_check CHECK (valid_until IS NULL
                    OR (accepted_at IS NOT NULL AND valid_until > accepted_at));
            CREATE INDEX caregiver_links_ended_by_index ON caregiver_links (ended_by);
            -- Q: ExpireCaregiverLinksJob (active links past valid_until).
            CREATE INDEX caregiver_links_valid_until_active_index ON caregiver_links (valid_until) WHERE status = 'active';
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP INDEX IF EXISTS caregiver_links_valid_until_active_index;
            DROP INDEX IF EXISTS caregiver_links_ended_by_index;
            ALTER TABLE caregiver_links
                DROP CONSTRAINT IF EXISTS caregiver_links_window_check,
                DROP CONSTRAINT IF EXISTS caregiver_links_revoked_check,
                DROP CONSTRAINT IF EXISTS caregiver_links_active_accepted_check,
                DROP COLUMN IF EXISTS ended_by,
                DROP COLUMN IF EXISTS valid_until;
            SQL);
    }
};
