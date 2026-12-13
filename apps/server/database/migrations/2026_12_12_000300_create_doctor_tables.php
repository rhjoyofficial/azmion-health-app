<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M03 doctors (spec/02 section 4): doctors, qualifications, credentials, approval reviews (APPEND-ONLY).
 * A trigger keeps doctors.user_id on a 'doctor' login (plan-WP-03 decision 4; spec/02 says it in words),
 * and a second one stops that login from changing kind while it is a doctor.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('doctors', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('user_id')->unique()->constrained('users')->restrictOnDelete();
            $table->text('full_name');
            $table->text('title')->nullable();
            $table->text('bmdc_number')->unique();
            $table->text('sex');
            $table->rawColumn('languages', 'text[]');
            $table->text('bio_en')->nullable();
            $table->text('bio_bn')->nullable();
            $table->text('contact_phone')->nullable();
            $table->foreignUuid('photo_file_id')->nullable()->index()->constrained('files')->nullOnDelete();
            $table->text('status');
            // Maintained by Actions (BR-03); false until an Action says otherwise, so a new row is never bookable by accident.
            $table->boolean('is_bookable')->default(false);
            $table->timestampTz('approved_at', 6)->nullable();
            $table->uuid('approved_by')->nullable();
            $table->text('payout_account_enc')->nullable();
            $table->timestampTz('payout_account_changed_at', 6)->nullable();
            $table->boolean('is_sample')->default(false);
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('doctor_qualifications', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('doctor_id')->index()->constrained('doctors')->cascadeOnDelete();
            $table->text('degree');
            $table->text('institute')->nullable();
            $table->smallInteger('year')->nullable();
            $table->smallInteger('sort');
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('doctor_credentials', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('doctor_id')->constrained('doctors')->restrictOnDelete();
            $table->text('type');
            $table->text('number')->nullable();
            $table->date('issued_on')->nullable();
            $table->date('expires_on')->nullable();
            $table->foreignUuid('file_id')->index()->constrained('files')->restrictOnDelete();
            $table->text('status');
            $table->uuid('verified_by')->nullable();
            $table->timestampTz('verified_at', 6)->nullable();
            $table->text('check_note')->nullable();
            $table->uuid('replaces_id')->nullable()->index();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));

            // Q: a doctor's credentials of one type (also serves the doctor_id foreign key).
            $table->index(['doctor_id', 'type']);
        });

        Schema::create('doctor_approval_reviews', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('doctor_id')->constrained('doctors')->restrictOnDelete();
            $table->foreignUuid('reviewer_id')->index()->constrained('users')->restrictOnDelete();
            $table->jsonb('checklist');
            $table->text('decision');
            $table->text('reason')->nullable();
            $table->timestampTz('decided_at', 6);
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE doctors
                ADD CONSTRAINT doctors_sex_check CHECK (sex IN ('female','male','other')),
                ADD CONSTRAINT doctors_status_check CHECK (status IN ('applied','under_review','approved','rejected','suspended','left')),
                ADD CONSTRAINT doctors_sample_bmdc_check CHECK (NOT is_sample OR bmdc_number LIKE 'SAMPLE-%');
            -- Q: search by name (F9).
            CREATE INDEX doctors_full_name_trgm_index ON doctors USING gin (full_name gin_trgm_ops);
            -- Q: directory list.
            CREATE INDEX doctors_bookable_index ON doctors (is_bookable) WHERE is_bookable;

            ALTER TABLE doctor_qualifications
                ADD CONSTRAINT doctor_qualifications_year_check CHECK (year BETWEEN 1950 AND 2100);

            ALTER TABLE doctor_credentials
                ADD CONSTRAINT doctor_credentials_type_check CHECK (type IN
                    ('bmdc_registration','degree_certificate','nid','specialist_certificate','other')),
                ADD CONSTRAINT doctor_credentials_status_check CHECK (status IN
                    ('pending','verified','rejected','expired','superseded')),
                -- Renewal chain (FR-DOC-08). Added here, not in the Blueprint: Laravel adds the primary key after the
                -- foreign keys, and a self reference needs the key first.
                ADD CONSTRAINT doctor_credentials_replaces_id_foreign FOREIGN KEY (replaces_id)
                    REFERENCES doctor_credentials (id) ON DELETE RESTRICT;
            -- Q: daily expiry job.
            CREATE INDEX doctor_credentials_expiry_index ON doctor_credentials (expires_on) WHERE status = 'verified';

            ALTER TABLE doctor_approval_reviews
                ADD CONSTRAINT doctor_approval_reviews_decision_check CHECK (decision IN ('approve','reject','request_changes')),
                ADD CONSTRAINT doctor_approval_reviews_reason_check CHECK (decision = 'approve' OR reason IS NOT NULL);
            -- Q: a doctor's review history, newest first.
            CREATE INDEX doctor_approval_reviews_doctor_index ON doctor_approval_reviews (doctor_id, decided_at DESC);
            CREATE TRIGGER doctor_approval_reviews_append_only BEFORE UPDATE OR DELETE ON doctor_approval_reviews
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            CREATE TRIGGER doctor_approval_reviews_no_truncate BEFORE TRUNCATE ON doctor_approval_reviews
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            -- A doctor row belongs to a 'doctor' login (plan-WP-03 decision 4).
            CREATE OR REPLACE FUNCTION doctors_user_kind_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                user_kind text;
            BEGIN
                SELECT account_kind INTO user_kind FROM users WHERE id = NEW.user_id;
                IF user_kind IS DISTINCT FROM 'doctor' THEN
                    RAISE EXCEPTION 'doctor needs a doctor account, user is %', user_kind
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER doctors_user_kind_guard BEFORE INSERT OR UPDATE OF user_id ON doctors
                FOR EACH ROW EXECUTE FUNCTION doctors_user_kind_guard();

            -- The same rule from the other side: a login that is a doctor keeps the kind 'doctor'.
            CREATE OR REPLACE FUNCTION users_doctor_kind_change_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.account_kind IS DISTINCT FROM 'doctor'
                   AND EXISTS (SELECT 1 FROM doctors WHERE user_id = NEW.id) THEN
                    RAISE EXCEPTION 'user % is a doctor; its account kind cannot change', NEW.id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER users_doctor_kind_change_guard BEFORE UPDATE OF account_kind ON users
                FOR EACH ROW EXECUTE FUNCTION users_doctor_kind_change_guard();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS users_doctor_kind_change_guard ON users');
        Schema::dropIfExists('doctor_approval_reviews');
        Schema::dropIfExists('doctor_credentials');
        Schema::dropIfExists('doctor_qualifications');
        Schema::dropIfExists('doctors');
        DB::unprepared('DROP FUNCTION IF EXISTS doctors_user_kind_guard(); DROP FUNCTION IF EXISTS users_doctor_kind_change_guard();');
    }
};
