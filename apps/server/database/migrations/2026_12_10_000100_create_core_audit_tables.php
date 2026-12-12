<?php

declare(strict_types=1);

use App\Core\Database\Partitions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * audit_logs (PARTITIONED monthly on occurred_at, APPEND-ONLY) and audit_seals (APPEND-ONLY), spec/02 section 2.
 * Only App\Core\Audit\AuditLogger writes audit_logs; only AuditSealer writes audit_seals.
 * No DEFAULT partition on purpose: a row for a month without a partition fails loudly, and a default
 * partition holding rows of a month would block creating that month's partition later. core:partitions
 * keeps the next months ready.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE audit_logs (
                id uuid NOT NULL DEFAULT uuidv7(),
                occurred_at timestamptz NOT NULL,
                actor_user_id uuid NULL,
                actor_role text NULL,
                acting_for_person_id uuid NULL,
                device_session_id uuid NULL,
                action text NOT NULL,
                subject_type text NOT NULL,
                subject_id uuid NOT NULL,
                before jsonb NULL,
                after jsonb NULL,
                reason text NULL,
                request_id uuid NULL,
                ip inet NULL,
                row_hash bytea NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (id, occurred_at)
            ) PARTITION BY RANGE (occurred_at);

            CREATE INDEX audit_logs_subject_index ON audit_logs (subject_type, subject_id, occurred_at DESC);
            CREATE INDEX audit_logs_actor_index ON audit_logs (actor_user_id, occurred_at DESC);
            CREATE INDEX audit_logs_occurred_at_brin ON audit_logs USING brin (occurred_at);

            -- A row trigger on the parent is cloned onto every partition, present and future.
            CREATE TRIGGER audit_logs_append_only BEFORE UPDATE OR DELETE ON audit_logs
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            CREATE TRIGGER audit_logs_no_truncate BEFORE TRUNCATE ON audit_logs
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            CREATE TABLE audit_seals (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                day date NOT NULL UNIQUE,
                row_count bigint NOT NULL,
                seal_hash bytea NOT NULL,
                previous_seal_hash bytea NULL,
                created_at timestamptz NOT NULL DEFAULT now()
            );

            CREATE TRIGGER audit_seals_append_only BEFORE UPDATE OR DELETE ON audit_seals
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            CREATE TRIGGER audit_seals_no_truncate BEFORE TRUNCATE ON audit_seals
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();
            SQL);

        // Real clock here: core.partitions.first_month through this month plus the months ahead.
        app(Partitions::class)->ensureFromFirstMonth('audit_logs');
    }

    public function down(): void
    {
        // Dropping the partitioned parent drops its partitions too.
        DB::unprepared('DROP TABLE IF EXISTS audit_seals; DROP TABLE IF EXISTS audit_logs;');
    }
};
