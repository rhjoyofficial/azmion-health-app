<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Operations records of M01 that point at no person (spec/02): deletion log (APPEND-ONLY, FR-FND-09, RT-11,
 * RT-34), backup runs (FR-FND-06), service checks (FR-FND-07), fraud signals (FR-FND-12).
 * emergency_accesses and export_jobs point at persons and are created after them (2026_12_12_000250).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deletion_logs', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->text('data_type');
            $table->uuid('record_id');
            // The tombstone id after erasure; no FK: the log outlives every record it describes.
            $table->uuid('person_id')->nullable()->index();
            $table->text('method');
            $table->text('trigger');
            $table->text('rule_key');
            $table->text('rule_value');
            $table->integer('files_deleted');
            $table->uuid('job_run_id');
            $table->timestampTz('deleted_at', 6);
            $table->timestampTz('shipped_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('backup_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->text('kind');
            $table->timestampTz('started_at', 6);
            $table->timestampTz('finished_at', 6)->nullable();
            $table->text('status');
            $table->text('target');
            $table->bigInteger('size_bytes')->nullable();
            $table->text('checksum')->nullable();
            $table->text('restored_into')->nullable();
            $table->jsonb('row_counts')->nullable();
            $table->text('error')->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('service_checks', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->text('service');
            $table->timestampTz('checked_at', 6);
            $table->boolean('ok');
            $table->integer('latency_ms')->nullable();
            $table->text('detail')->nullable();
            $table->timestampTz('alert_sent_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('fraud_signals', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->text('signal');
            $table->text('subject_type');
            $table->uuid('subject_id');
            $table->binary('device_fingerprint_hash')->nullable();
            $table->smallInteger('score');
            $table->jsonb('details');
            $table->text('status');
            $table->foreignUuid('reviewed_by')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->timestampTz('reviewed_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE deletion_logs
                ADD CONSTRAINT deletion_logs_method_check CHECK (method IN ('deleted','anonymised','tombstoned')),
                ADD CONSTRAINT deletion_logs_trigger_check CHECK (trigger IN ('retention','data_rights','admin')),
                ADD CONSTRAINT deletion_logs_files_deleted_check CHECK (files_deleted >= 0);
            -- Q: deletion history per data type.
            CREATE INDEX deletion_logs_type_index ON deletion_logs (data_type, deleted_at DESC);
            CREATE TRIGGER deletion_logs_append_only BEFORE UPDATE OR DELETE ON deletion_logs
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            CREATE TRIGGER deletion_logs_no_truncate BEFORE TRUNCATE ON deletion_logs
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            ALTER TABLE backup_runs
                ADD CONSTRAINT backup_runs_kind_check CHECK (kind IN ('db_dump','bucket_sync','restore_drill')),
                ADD CONSTRAINT backup_runs_status_check CHECK (status IN ('running','ok','failed')),
                ADD CONSTRAINT backup_runs_size_bytes_check CHECK (size_bytes IS NULL OR size_bytes >= 0);
            CREATE INDEX backup_runs_kind_index ON backup_runs (kind, started_at DESC);

            ALTER TABLE service_checks
                ADD CONSTRAINT service_checks_service_check CHECK (service IN
                    ('web','api','reverb','livekit','egress','ai','postgres','redis','storage','queue')),
                ADD CONSTRAINT service_checks_latency_check CHECK (latency_ms IS NULL OR latency_ms >= 0);
            CREATE INDEX service_checks_service_index ON service_checks (service, checked_at DESC);

            ALTER TABLE fraud_signals
                ADD CONSTRAINT fraud_signals_signal_check CHECK (signal IN
                    ('many_accounts_one_device','repeated_refunds','coupon_abuse','otp_flood','other')),
                ADD CONSTRAINT fraud_signals_score_check CHECK (score BETWEEN 0 AND 100),
                ADD CONSTRAINT fraud_signals_status_check CHECK (status IN ('open','dismissed','confirmed'));
            -- Q: fraud queue.
            CREATE INDEX fraud_signals_queue_index ON fraud_signals (status, created_at DESC);
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('fraud_signals');
        Schema::dropIfExists('service_checks');
        Schema::dropIfExists('backup_runs');
        Schema::dropIfExists('deletion_logs');
    }
};
