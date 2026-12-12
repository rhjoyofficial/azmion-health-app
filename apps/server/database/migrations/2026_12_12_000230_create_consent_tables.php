<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M02 consent (spec/02 section 3, FR-ACC-06, 07, 08, 13, 15): consent_documents, consent_records and the view
 * consent_current.
 * - A published text is evidence: a trigger freezes its words and identity once published (title, body, version,
 *   key, locale, audience, purposes, is_required, signup_tick, published_at, published_by), lets the status move only published -> retired, and refuses deleting it.
 * - consent_records is APPEND-ONLY (NFR-09), like audit_logs.
 * - consent_records.consult_id is a plain uuid until the consults table exists (WP-04, plan-WP-03 decision 1);
 *   target_id is polymorphic (no FK by design); device_session_id has no FK because device sessions are deleted by
 *   their retention job while consent records are kept for years.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('consent_documents', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->text('key');
            $table->text('audience');
            $table->rawColumn('purposes', 'text[]');
            $table->integer('version');
            $table->text('locale');
            $table->text('title');
            $table->text('body');
            $table->smallInteger('signup_tick')->nullable();
            $table->boolean('is_required');
            $table->text('status');
            $table->timestampTz('published_at', 6)->nullable();
            $table->foreignUuid('published_by')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('consent_records', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('person_id')->constrained('persons')->restrictOnDelete();
            $table->foreignUuid('given_by_user_id')->index()->constrained('users')->restrictOnDelete();
            $table->text('method');
            $table->text('proof_ref')->nullable();
            $table->bigInteger('recording_offset_ms')->nullable();
            $table->text('purpose')->nullable();
            $table->foreignUuid('consent_document_id')->index()->constrained('consent_documents')->restrictOnDelete();
            $table->text('action');
            $table->text('context');
            $table->uuid('consult_id')->nullable();
            $table->text('target_type')->nullable();
            $table->uuid('target_id')->nullable();
            $table->uuid('device_session_id')->nullable();
            $table->timestampTz('recorded_at', 6);
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE consent_documents
                ADD CONSTRAINT consent_documents_audience_check CHECK (audience IN ('patient','doctor','invitee','partner')),
                ADD CONSTRAINT consent_documents_purposes_check CHECK (cardinality(purposes) > 0
                    AND purposes <@ ARRAY['terms','privacy','recording','ai_listening','improvement','offers','consult','sharing']::text[]),
                ADD CONSTRAINT consent_documents_version_check CHECK (version >= 1),
                ADD CONSTRAINT consent_documents_locale_check CHECK (locale IN ('bn','en')),
                ADD CONSTRAINT consent_documents_signup_tick_check CHECK (signup_tick IN (1,2)),
                ADD CONSTRAINT consent_documents_status_check CHECK (status IN ('draft','published','retired')),
                ADD CONSTRAINT consent_documents_published_check CHECK (status = 'draft' OR published_at IS NOT NULL),
                ADD CONSTRAINT consent_documents_key_version_locale_unique UNIQUE (key, version, locale);

            CREATE OR REPLACE FUNCTION consent_documents_freeze_published() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    -- Retired means "was published, then replaced": a text is never stored retired (verifier round 2).
                    IF NEW.status = 'retired' THEN
                        RAISE EXCEPTION 'consent document % cannot be stored as retired; publish it first', NEW.id
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                IF OLD.status = 'draft' THEN
                    -- A draft is published first; it never goes straight to retired (verifier round 1).
                    IF TG_OP = 'UPDATE' AND NEW.status = 'retired' THEN
                        RAISE EXCEPTION 'consent document % cannot go from draft to retired', OLD.id
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
                END IF;
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'consent document % is % and cannot be deleted (evidence)', OLD.id, OLD.status
                        USING ERRCODE = 'restrict_violation';
                END IF;
                -- What the person agreed to includes whether it was required, which tick it sat under, and who published it when.
                IF (NEW.id, NEW.title, NEW.body, NEW.version, NEW.key, NEW.locale, NEW.audience, NEW.purposes,
                    NEW.is_required, NEW.signup_tick, NEW.published_at, NEW.published_by)
                   IS DISTINCT FROM (OLD.id, OLD.title, OLD.body, OLD.version, OLD.key, OLD.locale, OLD.audience, OLD.purposes,
                    OLD.is_required, OLD.signup_tick, OLD.published_at, OLD.published_by) THEN
                    RAISE EXCEPTION 'consent document % is %: its text is frozen; publish a new version', OLD.id, OLD.status
                        USING ERRCODE = 'restrict_violation';
                END IF;
                IF NEW.status IS DISTINCT FROM OLD.status AND NOT (OLD.status = 'published' AND NEW.status = 'retired') THEN
                    RAISE EXCEPTION 'consent document % cannot go from % to %', OLD.id, OLD.status, NEW.status
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER consent_documents_freeze_published BEFORE INSERT OR UPDATE OR DELETE ON consent_documents
                FOR EACH ROW EXECUTE FUNCTION consent_documents_freeze_published();

            ALTER TABLE consent_records
                ADD CONSTRAINT consent_records_method_check CHECK (method IN ('in_app_tick','caregiver_on_behalf','doctor_verbal','patient_otp')),
                ADD CONSTRAINT consent_records_purpose_check CHECK (purpose IN
                    ('terms','privacy','recording','ai_listening','improvement','offers','consult','sharing')),
                ADD CONSTRAINT consent_records_action_check CHECK (action IN ('given','withdrawn')),
                ADD CONSTRAINT consent_records_context_check CHECK (context IN ('signup','reconsent','consult','pharmacy_send',
                    'referral','bionic_link','caregiver_link','settings','doctor_onboarding','call_invite')),
                ADD CONSTRAINT consent_records_doctor_verbal_check CHECK (method <> 'doctor_verbal'
                    OR (context = 'consult' AND recording_offset_ms IS NOT NULL)),
                ADD CONSTRAINT consent_records_patient_otp_check CHECK (method <> 'patient_otp' OR proof_ref IS NOT NULL),
                ADD CONSTRAINT consent_records_recording_offset_check CHECK (recording_offset_ms IS NULL OR recording_offset_ms >= 0),
                ADD CONSTRAINT consent_records_target_pair_check CHECK ((target_type IS NULL) = (target_id IS NULL));
            -- Q: current state of each consent = latest row.
            CREATE INDEX consent_records_current_index ON consent_records (person_id, consent_document_id, recorded_at DESC);
            -- Q: call start check "consult consent exists". FK consults RESTRICT comes with the consults table (WP-04).
            CREATE INDEX consent_records_consult_id_index ON consent_records (consult_id);
            CREATE TRIGGER consent_records_append_only BEFORE UPDATE OR DELETE ON consent_records
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            CREATE TRIGGER consent_records_no_truncate BEFORE TRUNCATE ON consent_records
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            -- Current state: the latest record per person and consent key, with the document it pinned.
            -- One current row per person, document key AND purpose (RT-42): a withdrawal of one purpose alone (for
            -- example ai_listening, CR-07) must not read as the whole document withdrawn. purpose NULL = the whole
            -- document. Departure from spec/02's DISTINCT ON (person_id, key), lead decision 12 Dec 2026.
            CREATE VIEW consent_current AS
                SELECT DISTINCT ON (r.person_id, d.key, r.purpose)
                    r.person_id, d.key, r.id AS consent_record_id, r.consent_document_id, d.version, d.locale,
                    d.audience, d.purposes, r.action, r.purpose, r.method, r.context, r.given_by_user_id,
                    r.consult_id, r.recorded_at
                FROM consent_records r
                JOIN consent_documents d ON d.id = r.consent_document_id
                ORDER BY r.person_id, d.key, r.purpose, r.recorded_at DESC, r.id DESC;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP VIEW IF EXISTS consent_current');
        Schema::dropIfExists('consent_records');
        Schema::dropIfExists('consent_documents');
        DB::unprepared('DROP FUNCTION IF EXISTS consent_documents_freeze_published();');
    }
};
