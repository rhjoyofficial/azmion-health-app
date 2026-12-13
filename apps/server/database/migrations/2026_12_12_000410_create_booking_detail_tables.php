<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M04 booking details (spec/02 section 5, FR-BKG-07 to 09, 11, 12, 14): assist_sessions, intake_form_templates,
 * intake_forms, voice_notes, danger_sign_checks, referrals, no_show_records; then the bookings.danger_check_id FK,
 * because danger_sign_checks is created here. down() drops that FK first.
 * Plain indexed uuids until their target exists (plan-WP-03 decision 1): assist_sessions.consult_id and
 * referrals.from_consult_id (consults, WP-04), no_show_records.refund_id (refunds, WP-04),
 * voice_notes.summary_draft_id (ai_drafts, WP-05; the FK will be SET NULL).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assist_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            // Indexed by assist_sessions_open_index below (users are never deleted, they become tombstones).
            $table->foreignUuid('health_worker_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('person_id')->index()->constrained('persons')->restrictOnDelete();
            $table->text('opened_by');
            $table->timestampTz('code_verified_at', 6)->nullable();
            $table->foreignUuid('booking_id')->nullable()->index()->constrained('bookings')->restrictOnDelete();
            $table->uuid('consult_id')->nullable()->index();
            $table->text('status');
            $table->timestampTz('expires_at', 6);
            $table->timestampTz('closed_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('intake_form_templates', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            // NULL = the template for every speciality. Indexed by the UNIQUE below.
            $table->foreignUuid('speciality_id')->nullable()->constrained('specialities')->restrictOnDelete();
            $table->integer('version');
            $table->text('status');
            $table->jsonb('questions');
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('intake_forms', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('booking_id')->unique()->constrained('bookings')->cascadeOnDelete();
            $table->foreignUuid('template_id')->index()->constrained('intake_form_templates')->restrictOnDelete();
            $table->text('answers_enc');
            $table->foreignUuid('submitted_by')->index()->constrained('users')->restrictOnDelete();
            $table->timestampTz('submitted_at', 6);
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('voice_notes', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('booking_id')->index()->constrained('bookings')->cascadeOnDelete();
            $table->foreignUuid('file_id')->index()->constrained('files')->restrictOnDelete();
            $table->integer('duration_s');
            $table->uuid('summary_draft_id')->nullable()->index();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('danger_sign_checks', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            // Indexed by danger_sign_checks_person_index below.
            $table->foreignUuid('person_id')->constrained('persons')->restrictOnDelete();
            $table->foreignUuid('checked_by_user_id')->index()->constrained('users')->restrictOnDelete();
            $table->text('context');
            // The rule set version the check used.
            $table->foreignUuid('rule_set_id')->index()->constrained('rule_sets')->restrictOnDelete();
            $table->rawColumn('ticked_sign_ids', 'uuid[]');
            $table->text('outcome');
            $table->timestampTz('emergency_shown_at', 6)->nullable();
            $table->text('continued_to')->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('referrals', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->uuid('from_consult_id')->index();
            $table->foreignUuid('from_doctor_id')->index()->constrained('doctors')->restrictOnDelete();
            $table->text('kind');
            // Indexed by referrals_to_doctor_index below.
            $table->foreignUuid('to_doctor_id')->nullable()->constrained('doctors')->restrictOnDelete();
            $table->foreignUuid('to_speciality_id')->nullable()->index()->constrained('specialities')->restrictOnDelete();
            $table->text('reason_enc');
            // Required before the receiver sees records (checked in the Action).
            $table->foreignUuid('consent_record_id')->nullable()->index()->constrained('consent_records')->restrictOnDelete();
            $table->text('status');
            $table->foreignUuid('booking_id')->nullable()->index()->constrained('bookings')->restrictOnDelete();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('no_show_records', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            // Indexed by the UNIQUE (booking_id, party) below.
            $table->foreignUuid('booking_id')->constrained('bookings')->restrictOnDelete();
            $table->text('party');
            $table->timestampTz('detected_at', 6);
            // The setting values the rule used.
            $table->jsonb('rule_snapshot');
            $table->bigInteger('fee_taka');
            $table->uuid('refund_id')->nullable()->index();
            $table->foreignUuid('journal_entry_id')->nullable()->index()->constrained('journal_entries')->restrictOnDelete();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));

            $table->unique(['booking_id', 'party']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE assist_sessions
                ADD CONSTRAINT assist_sessions_opened_by_check CHECK (opened_by IN ('lookup_code','registered_here')),
                -- The row exists only after the patient's code verified, or when the patient registered in person (RT-08).
                ADD CONSTRAINT assist_sessions_code_verified_check CHECK (opened_by <> 'lookup_code' OR code_verified_at IS NOT NULL),
                ADD CONSTRAINT assist_sessions_status_check CHECK (status IN ('open','closed','expired'));
            CREATE UNIQUE INDEX assist_sessions_one_open_unique ON assist_sessions (health_worker_user_id, person_id)
                WHERE status = 'open';
            -- Q: my assisted patients today.
            CREATE INDEX assist_sessions_open_index ON assist_sessions (health_worker_user_id) WHERE status = 'open';

            ALTER TABLE intake_form_templates
                ADD CONSTRAINT intake_form_templates_status_check CHECK (status IN ('draft','published','retired')),
                -- NULLS NOT DISTINCT: two templates for every speciality (speciality_id NULL) may not share a version.
                ADD CONSTRAINT intake_form_templates_speciality_version_unique UNIQUE NULLS NOT DISTINCT (speciality_id, version);

            ALTER TABLE voice_notes
                -- 600 s is the hard ceiling; the working limit is the setting intake.voice_note.max_seconds.
                ADD CONSTRAINT voice_notes_duration_s_check CHECK (duration_s BETWEEN 1 AND 600);

            ALTER TABLE danger_sign_checks
                ADD CONSTRAINT danger_sign_checks_context_check CHECK (context IN ('booking','ai_chat','instant')),
                ADD CONSTRAINT danger_sign_checks_outcome_check CHECK (outcome IN ('clear','emergency_shown')),
                ADD CONSTRAINT danger_sign_checks_continued_to_check CHECK (continued_to IN ('booking','duty_doctor','left'));
            -- Q: a person's latest danger-sign checks (also serves the person_id foreign key).
            CREATE INDEX danger_sign_checks_person_index ON danger_sign_checks (person_id, created_at DESC);

            ALTER TABLE referrals
                ADD CONSTRAINT referrals_kind_check CHECK (kind IN ('referral','second_opinion')),
                ADD CONSTRAINT referrals_target_check CHECK (to_doctor_id IS NOT NULL OR to_speciality_id IS NOT NULL),
                ADD CONSTRAINT referrals_status_check CHECK (status IN
                    ('proposed','patient_consented','booked','declined','expired'));
            -- Q: referrals waiting for a doctor (also serves the to_doctor_id foreign key).
            CREATE INDEX referrals_to_doctor_index ON referrals (to_doctor_id, status);

            ALTER TABLE no_show_records
                ADD CONSTRAINT no_show_records_party_check CHECK (party IN ('patient','doctor')),
                ADD CONSTRAINT no_show_records_fee_taka_check CHECK (fee_taka >= 0);

            ALTER TABLE bookings
                ADD CONSTRAINT bookings_danger_check_id_foreign FOREIGN KEY (danger_check_id)
                    REFERENCES danger_sign_checks (id) ON DELETE RESTRICT;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE bookings DROP CONSTRAINT IF EXISTS bookings_danger_check_id_foreign');
        Schema::dropIfExists('no_show_records');
        Schema::dropIfExists('referrals');
        Schema::dropIfExists('danger_sign_checks');
        Schema::dropIfExists('voice_notes');
        Schema::dropIfExists('intake_forms');
        Schema::dropIfExists('intake_form_templates');
        Schema::dropIfExists('assist_sessions');
    }
};
