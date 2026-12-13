<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M02 requests handled by support and operations (spec/02 section 3): phone_change_requests (FR-ACC-14),
 * data_rights_requests (FR-ACC-11). data_rights_requests.export_job_id gets its FK (export_jobs SET NULL) in
 * 2026_12_12_000250, which creates export_jobs after persons.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('phone_change_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('user_id')->index()->constrained('users')->restrictOnDelete();
            $table->binary('old_phone_hash');
            $table->binary('new_phone_hash');
            $table->text('method');
            $table->text('status');
            $table->foreignUuid('checked_by')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->text('check_note')->nullable();
            $table->timestampTz('completed_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('data_rights_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('person_id')->index()->constrained('persons')->restrictOnDelete();
            $table->foreignUuid('requested_by')->index()->constrained('users')->restrictOnDelete();
            $table->text('type');
            $table->text('details_enc')->nullable();
            $table->text('status');
            $table->foreignUuid('assigned_to')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->timestampTz('due_at', 6);
            $table->text('outcome_enc')->nullable();
            $table->uuid('export_job_id')->nullable()->index();
            $table->timestampTz('closed_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE phone_change_requests
                ADD CONSTRAINT phone_change_requests_method_check CHECK (method IN ('old_and_new_codes','support_check')),
                ADD CONSTRAINT phone_change_requests_status_check CHECK (status IN ('pending','verified','rejected','completed')),
                ADD CONSTRAINT phone_change_requests_old_phone_hash_check CHECK (octet_length(old_phone_hash) = 32),
                ADD CONSTRAINT phone_change_requests_new_phone_hash_check CHECK (octet_length(new_phone_hash) = 32),
                ADD CONSTRAINT phone_change_requests_new_phone_check CHECK (new_phone_hash <> old_phone_hash);
            -- Q: support queue.
            CREATE INDEX phone_change_requests_pending_index ON phone_change_requests (status) WHERE status = 'pending';

            ALTER TABLE data_rights_requests
                ADD CONSTRAINT data_rights_requests_type_check CHECK (type IN ('export','correction','deletion')),
                ADD CONSTRAINT data_rights_requests_status_check CHECK (status IN
                    ('received','in_progress','waiting_patient','done','refused'));
            -- Q: ops queue sorted by due date.
            CREATE INDEX data_rights_requests_queue_index ON data_rights_requests (status, due_at);
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('data_rights_requests');
        Schema::dropIfExists('phone_change_requests');
    }
};
