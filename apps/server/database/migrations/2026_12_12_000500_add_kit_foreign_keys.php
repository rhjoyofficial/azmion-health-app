<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Foreign keys that had to wait for WP-03 tables (plan-WP-03 decision 2; app/Core/README.md "FKs added later"):
 * - files.owner_person_id, access_logs.person_id -> persons; access_logs.emergency_access_id -> emergency_accesses.
 * - notification_templates.edited_by -> users, now that the system user exists (decision 7).
 * - doctors.approved_by, doctor_credentials.verified_by -> users SET NULL: spec/02 names no FK for these two author
 *   columns while every similar one has "FK users SET NULL"; same meaning, recorded as a spec change.
 * Left WITHOUT a FK on purpose: access_logs.user_id, audit_logs actor columns, notifications.user_id/person_id
 * (very large partitioned tables, and users are tombstoned, never deleted), deletion_logs.person_id (the log
 * outlives every record it describes).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE files ADD CONSTRAINT files_owner_person_id_foreign
                FOREIGN KEY (owner_person_id) REFERENCES persons (id) ON DELETE RESTRICT;

            -- On the partitioned parent: every partition, now and future, gets the key.
            ALTER TABLE access_logs ADD CONSTRAINT access_logs_person_id_foreign
                FOREIGN KEY (person_id) REFERENCES persons (id) ON DELETE RESTRICT;
            -- Most rows have no emergency access: a partial index keeps the big table's index small.
            CREATE INDEX access_logs_emergency_access_id_index ON access_logs (emergency_access_id)
                WHERE emergency_access_id IS NOT NULL;
            ALTER TABLE access_logs ADD CONSTRAINT access_logs_emergency_access_id_foreign
                FOREIGN KEY (emergency_access_id) REFERENCES emergency_accesses (id) ON DELETE RESTRICT;

            CREATE INDEX IF NOT EXISTS notification_templates_edited_by_index ON notification_templates (edited_by);
            ALTER TABLE notification_templates ADD CONSTRAINT notification_templates_edited_by_foreign
                FOREIGN KEY (edited_by) REFERENCES users (id) ON DELETE RESTRICT;

            CREATE INDEX IF NOT EXISTS doctors_approved_by_index ON doctors (approved_by);
            ALTER TABLE doctors ADD CONSTRAINT doctors_approved_by_foreign
                FOREIGN KEY (approved_by) REFERENCES users (id) ON DELETE SET NULL;
            CREATE INDEX IF NOT EXISTS doctor_credentials_verified_by_index ON doctor_credentials (verified_by);
            ALTER TABLE doctor_credentials ADD CONSTRAINT doctor_credentials_verified_by_foreign
                FOREIGN KEY (verified_by) REFERENCES users (id) ON DELETE SET NULL;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE doctor_credentials DROP CONSTRAINT doctor_credentials_verified_by_foreign;
            DROP INDEX IF EXISTS doctor_credentials_verified_by_index;
            ALTER TABLE doctors DROP CONSTRAINT doctors_approved_by_foreign;
            DROP INDEX IF EXISTS doctors_approved_by_index;
            ALTER TABLE notification_templates DROP CONSTRAINT notification_templates_edited_by_foreign;
            DROP INDEX IF EXISTS notification_templates_edited_by_index;
            ALTER TABLE access_logs DROP CONSTRAINT access_logs_emergency_access_id_foreign;
            DROP INDEX IF EXISTS access_logs_emergency_access_id_index;
            ALTER TABLE access_logs DROP CONSTRAINT access_logs_person_id_foreign;
            ALTER TABLE files DROP CONSTRAINT files_owner_person_id_foreign;
            SQL);
    }
};
