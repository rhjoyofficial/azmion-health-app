<?php

declare(strict_types=1);

use App\Core\Database\Partitions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * access_logs: reads of sensitive records (spec/02 section 2), PARTITIONED monthly on occurred_at, APPEND-ONLY.
 * Only App\Core\Audit\AccessLogger writes it. FKs to persons and emergency_accesses arrive with those tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE access_logs (
                id uuid NOT NULL DEFAULT uuidv7(),
                occurred_at timestamptz NOT NULL,
                user_id uuid NOT NULL,
                role text NOT NULL,
                person_id uuid NOT NULL,
                subject_type text NOT NULL,
                subject_id uuid NOT NULL,
                basis text NOT NULL CHECK (basis IN ('own', 'acting_for', 'consult', 'share', 'emergency', 'partner_order', 'staff_permission')),
                emergency_access_id uuid NULL,
                ip inet NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (id, occurred_at)
            ) PARTITION BY RANGE (occurred_at);

            CREATE INDEX access_logs_person_index ON access_logs (person_id, occurred_at DESC);

            CREATE TRIGGER access_logs_append_only BEFORE UPDATE OR DELETE ON access_logs
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            CREATE TRIGGER access_logs_no_truncate BEFORE TRUNCATE ON access_logs
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();
            SQL);

        app(Partitions::class)->ensureFromFirstMonth('access_logs');
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS access_logs');
    }
};
