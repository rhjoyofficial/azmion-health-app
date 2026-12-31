<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Backups and what was deleted since (plan-WP-25, "Database first", decisions 1 to 6, 13 and 14).
 *
 * - deletion_shipments: one row for each file of the deletion log that lies outside the database, an hour each, chained by hash, and the line of
 *   the running log (pg_walfile_name, the first 8 letters) it was written on.
 * - deletion_logs.shipped_at goes: the table refuses every UPDATE, so nothing could ever fill it.
 * - service_checks: the four parts of a backup are watched like a service.
 * - backup_runs: the kinds of a store with a running log, one run of a kind at a time, and what a restore proved.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE deletion_shipments (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                number bigint NOT NULL,
                until timestamptz(6) NOT NULL,
                rows integer NOT NULL,
                sha256 text NOT NULL,
                previous_sha256 text NULL,
                -- A database that comes back from a copy goes on with a new line of its running log.
                timeline text NOT NULL DEFAULT left(pg_walfile_name(pg_current_wal_lsn()), 8),
                sent_at timestamptz(6) NOT NULL DEFAULT now(),
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT deletion_shipments_number_unique UNIQUE (number),
                CONSTRAINT deletion_shipments_number_check CHECK (number > 0 AND (number = 1) = (previous_sha256 IS NULL)),
                CONSTRAINT deletion_shipments_rows_check CHECK (rows >= 0),
                CONSTRAINT deletion_shipments_sha256_check CHECK (sha256 ~ '^[0-9a-f]{64}$' AND previous_sha256 ~ '^[0-9a-f]{64}$')
            );
            CREATE TRIGGER deletion_shipments_append_only BEFORE UPDATE OR DELETE ON deletion_shipments
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            CREATE TRIGGER deletion_shipments_no_truncate BEFORE TRUNCATE ON deletion_shipments
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            ALTER TABLE deletion_logs DROP COLUMN shipped_at;
            -- Q: what was written since the last file went out.
            CREATE INDEX deletion_logs_created_index ON deletion_logs (created_at);

            ALTER TABLE backup_runs DROP CONSTRAINT backup_runs_kind_check;
            UPDATE backup_runs SET kind = CASE kind WHEN 'db_dump' THEN 'db_full' WHEN 'bucket_sync' THEN 'files_copy' ELSE kind END;
            -- A run nobody finished would hold its kind for ever.
            UPDATE backup_runs SET status = 'failed', finished_at = now(), error = 'never finished' WHERE status = 'running';
            ALTER TABLE backup_runs
                ADD COLUMN label text NULL,
                ADD COLUMN data_until timestamptz(6) NULL,
                ADD COLUMN proof jsonb NULL,
                ADD CONSTRAINT backup_runs_kind_check CHECK (kind IN ('db_full','db_diff','files_copy','restore_drill','restore_replay')),
                ADD CONSTRAINT backup_runs_proof_check CHECK (proof IS NULL OR kind IN ('restore_drill','restore_replay'));
            CREATE UNIQUE INDEX backup_runs_one_running_unique ON backup_runs (kind) WHERE status = 'running';

            ALTER TABLE service_checks DROP CONSTRAINT service_checks_service_check,
                ADD CONSTRAINT service_checks_service_check CHECK (service IN ('web','api','reverb','livekit','egress','ai','postgres','redis','storage','queue',
                    'backup_database','backup_files','backup_restore','backup_deletions'));
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DELETE FROM service_checks WHERE service LIKE 'backup\_%';
            ALTER TABLE service_checks DROP CONSTRAINT service_checks_service_check,
                ADD CONSTRAINT service_checks_service_check CHECK (service IN ('web','api','reverb','livekit','egress','ai','postgres','redis','storage','queue'));

            DROP INDEX backup_runs_one_running_unique;
            ALTER TABLE backup_runs
                DROP CONSTRAINT backup_runs_kind_check, DROP CONSTRAINT backup_runs_proof_check,
                DROP COLUMN label, DROP COLUMN data_until, DROP COLUMN proof;
            DELETE FROM backup_runs WHERE kind = 'restore_replay';
            UPDATE backup_runs SET kind = CASE kind WHEN 'db_full' THEN 'db_dump' WHEN 'db_diff' THEN 'db_dump' WHEN 'files_copy' THEN 'bucket_sync' ELSE kind END;
            ALTER TABLE backup_runs ADD CONSTRAINT backup_runs_kind_check CHECK (kind IN ('db_dump','bucket_sync','restore_drill'));

            DROP INDEX deletion_logs_created_index;
            ALTER TABLE deletion_logs ADD COLUMN shipped_at timestamptz(6) NULL;
            DROP TABLE deletion_shipments;
            SQL);
    }
};
