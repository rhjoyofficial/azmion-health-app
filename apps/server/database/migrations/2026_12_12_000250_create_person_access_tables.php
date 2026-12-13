<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The two M01 tables that point at persons, so they come after M02 (spec/02 section 2):
 * - emergency_accesses (FR-FND-14, A16, RT-04): APPEND-ONLY except the review. DELETE and TRUNCATE are refused;
 *   an UPDATE may only fill reviewed_by, reviewed_at, review_outcome and patient_notified_at, each once (NULL to a
 *   value). context_id is polymorphic (consult, queue entry, critical alert, doctor chat): no FK by design.
 * - export_jobs (FR-ACC-11, FR-ADM-08, FR-FND-08).
 * Also the FK data_rights_requests.export_job_id -> export_jobs (SET NULL, spec/02), which had to wait for this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('emergency_accesses', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('user_id')->index()->constrained('users')->restrictOnDelete();
            $table->text('actor_role');
            $table->foreignUuid('person_id')->constrained('persons')->restrictOnDelete();
            $table->text('context_type');
            $table->uuid('context_id');
            $table->text('reason');
            $table->timestampTz('opened_at', 6);
            $table->timestampTz('expires_at', 6);
            $table->timestampTz('admin_alerted_at', 6);
            $table->timestampTz('patient_notified_at', 6)->nullable();
            $table->foreignUuid('reviewed_by')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->timestampTz('reviewed_at', 6)->nullable();
            $table->text('review_outcome')->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('export_jobs', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->text('kind');
            $table->foreignUuid('requested_by')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('person_id')->nullable()->index()->constrained('persons')->restrictOnDelete();
            $table->jsonb('params');
            $table->text('status');
            $table->foreignUuid('file_id')->nullable()->index()->constrained('files')->restrictOnDelete();
            $table->integer('row_count')->nullable();
            $table->jsonb('fhir_validation')->nullable();
            $table->timestampTz('expires_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE emergency_accesses
                ADD CONSTRAINT emergency_accesses_actor_role_check CHECK (actor_role IN ('duty_doctor','duty_supervisor')),
                ADD CONSTRAINT emergency_accesses_context_type_check CHECK (context_type IN
                    ('consult','queue_entry','critical_alert','doctor_chat')),
                ADD CONSTRAINT emergency_accesses_reason_check CHECK (char_length(reason) >= 20),
                ADD CONSTRAINT emergency_accesses_expires_at_check CHECK (expires_at > opened_at),
                ADD CONSTRAINT emergency_accesses_review_outcome_check CHECK (review_outcome IN
                    ('justified','not_justified','needs_followup')),
                ADD CONSTRAINT emergency_accesses_review_pair_check CHECK ((reviewed_at IS NULL) = (review_outcome IS NULL)),
                -- A review always names its reviewer (verifier round 1).
                ADD CONSTRAINT emergency_accesses_reviewer_check CHECK (reviewed_at IS NULL OR reviewed_by IS NOT NULL);
            -- Q: emergency openings of one person (access history, audits).
            CREATE INDEX emergency_accesses_person_index ON emergency_accesses (person_id, opened_at DESC);
            -- Q: review queue.
            CREATE INDEX emergency_accesses_review_queue_index ON emergency_accesses (reviewed_at) WHERE reviewed_at IS NULL;

            CREATE OR REPLACE FUNCTION emergency_accesses_review_only() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                review_columns text[] := ARRAY['reviewed_by','reviewed_at','review_outcome','patient_notified_at'];
                old_row jsonb := to_jsonb(OLD);
                new_row jsonb := to_jsonb(NEW);
                col text;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'append-only table emergency_accesses: DELETE refused' USING ERRCODE = 'restrict_violation';
                END IF;
                -- Compared as jsonb minus the review columns, so a column added later is frozen too.
                IF (new_row - review_columns) IS DISTINCT FROM (old_row - review_columns) THEN
                    RAISE EXCEPTION 'append-only table emergency_accesses: only the review columns and patient_notified_at may change'
                        USING ERRCODE = 'restrict_violation';
                END IF;
                FOREACH col IN ARRAY review_columns LOOP
                    IF old_row->col <> 'null'::jsonb AND (new_row->col) IS DISTINCT FROM (old_row->col) THEN
                        RAISE EXCEPTION 'emergency_accesses.% is set once and cannot change', col
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                END LOOP;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER emergency_accesses_review_only BEFORE UPDATE OR DELETE ON emergency_accesses
                FOR EACH ROW EXECUTE FUNCTION emergency_accesses_review_only();
            CREATE TRIGGER emergency_accesses_no_truncate BEFORE TRUNCATE ON emergency_accesses
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            ALTER TABLE export_jobs
                ADD CONSTRAINT export_jobs_kind_check CHECK (kind IN ('my_data','admin_report','fhir_bundle')),
                ADD CONSTRAINT export_jobs_status_check CHECK (status IN ('queued','running','ready','failed','expired')),
                ADD CONSTRAINT export_jobs_row_count_check CHECK (row_count IS NULL OR row_count >= 0);
            -- Q: my exports / exports I requested, newest first.
            CREATE INDEX export_jobs_requested_by_index ON export_jobs (requested_by, created_at DESC);

            ALTER TABLE data_rights_requests
                ADD CONSTRAINT data_rights_requests_export_job_id_foreign FOREIGN KEY (export_job_id)
                    REFERENCES export_jobs (id) ON DELETE SET NULL;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE data_rights_requests DROP CONSTRAINT IF EXISTS data_rights_requests_export_job_id_foreign');
        Schema::dropIfExists('export_jobs');
        Schema::dropIfExists('emergency_accesses');
        DB::unprepared('DROP FUNCTION IF EXISTS emergency_accesses_review_only();');
    }
};
