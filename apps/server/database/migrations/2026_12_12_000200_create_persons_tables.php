<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M02 patient profiles (spec/02 section 3): persons, person_identities, person_allergies, person_conditions.
 * persons.upazila_id (areas, WP-05) and person_conditions.consult_id (consults, WP-04) are plain uuid columns
 * with an index until their target table exists (plan-WP-03 decision 1).
 * A trigger keeps persons.user_id on patient logins only (plan-WP-03 decision 4; spec/02 users: "a 'patient'
 * account holds only patient-side roles").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('persons', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('display_name');
            $table->date('birth_date')->nullable();
            $table->text('sex');
            $table->uuid('upazila_id')->nullable();
            $table->text('preferred_language');
            $table->text('blood_group')->nullable();
            $table->smallInteger('completeness_pct');
            $table->timestampTz('own_account_offer_at', 6)->nullable();
            $table->timestampTz('own_account_moved_at', 6)->nullable();
            $table->foreignUuid('created_by')->index()->constrained('users')->restrictOnDelete();
            $table->boolean('is_sample')->default(false);
            $table->timestampTz('deleted_at', 6)->nullable();
            $table->timestampTz('erased_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('person_identities', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('person_id')->unique()->constrained('persons')->cascadeOnDelete();
            $table->text('nid_number_enc')->nullable();
            $table->binary('nid_hash')->nullable();
            $table->text('address_enc')->nullable();
            $table->timestampTz('verified_at', 6)->nullable();
            $table->foreignUuid('verified_by')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('person_allergies', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('person_id')->index()->constrained('persons')->cascadeOnDelete();
            $table->text('substance');
            $table->text('substance_generic')->nullable();
            $table->text('reaction_enc')->nullable();
            $table->text('severity')->nullable();
            $table->foreignUuid('recorded_by')->index()->constrained('users')->restrictOnDelete();
            $table->text('source');
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('person_conditions', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('person_id')->constrained('persons')->cascadeOnDelete();
            $table->text('code')->nullable();
            $table->text('text_enc');
            $table->date('onset_on')->nullable();
            $table->text('status');
            $table->foreignUuid('recorded_by')->index()->constrained('users')->restrictOnDelete();
            // FK consults SET NULL comes with the consults table (WP-04, plan-WP-03 decision 1).
            $table->uuid('consult_id')->nullable()->index();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE persons
                ADD CONSTRAINT persons_sex_check CHECK (sex IN ('female','male','other','unknown')),
                ADD CONSTRAINT persons_preferred_language_check CHECK (preferred_language IN ('bn','en')),
                ADD CONSTRAINT persons_blood_group_check CHECK (blood_group IN ('A+','A-','B+','B-','AB+','AB-','O+','O-')),
                ADD CONSTRAINT persons_completeness_pct_check CHECK (completeness_pct BETWEEN 0 AND 100),
                ADD CONSTRAINT persons_birth_date_check CHECK (erased_at IS NOT NULL OR birth_date IS NOT NULL);
            -- One profile per login; NULL = dependant without a login.
            CREATE UNIQUE INDEX persons_user_id_unique ON persons (user_id) WHERE user_id IS NOT NULL;
            -- Q: coverage and area reports. FK areas RESTRICT comes with the areas table (WP-05).
            CREATE INDEX persons_upazila_id_index ON persons (upazila_id);
            -- Q: daily own-account age job (dependants reaching the own-account age).
            CREATE INDEX persons_dependant_birth_date_index ON persons (birth_date) WHERE user_id IS NULL;

            ALTER TABLE person_identities
                ADD CONSTRAINT person_identities_nid_hash_check CHECK (nid_hash IS NULL OR octet_length(nid_hash) = 32),
                ADD CONSTRAINT person_identities_nid_pair_check CHECK ((nid_number_enc IS NULL) = (nid_hash IS NULL));
            CREATE UNIQUE INDEX person_identities_nid_hash_unique ON person_identities (nid_hash) WHERE nid_hash IS NOT NULL;

            ALTER TABLE person_allergies
                ADD CONSTRAINT person_allergies_severity_check CHECK (severity IN ('mild','moderate','severe','unknown')),
                ADD CONSTRAINT person_allergies_source_check CHECK (source IN ('patient','doctor','import'));

            ALTER TABLE person_conditions
                ADD CONSTRAINT person_conditions_status_check CHECK (status IN ('active','resolved','unknown'));
            -- Q: a person's active conditions (history panel, doctor view).
            CREATE INDEX person_conditions_person_status_index ON person_conditions (person_id, status);

            -- A profile with a login belongs to a patient login (a doctor or staff member who is also a patient
            -- has a separate patient account, RT-17).
            CREATE OR REPLACE FUNCTION persons_user_kind_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                user_kind text;
            BEGIN
                IF NEW.user_id IS NULL THEN
                    RETURN NEW;
                END IF;
                SELECT account_kind INTO user_kind FROM users WHERE id = NEW.user_id;
                IF user_kind IS DISTINCT FROM 'patient' THEN
                    RAISE EXCEPTION 'persons.user_id needs a patient account, user % is %', NEW.user_id, user_kind
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER persons_user_kind_guard BEFORE INSERT OR UPDATE OF user_id ON persons
                FOR EACH ROW EXECUTE FUNCTION persons_user_kind_guard();

            -- The other side: a login that has a patient profile cannot turn into another kind.
            CREATE OR REPLACE FUNCTION users_person_kind_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.account_kind IS DISTINCT FROM 'patient'
                   AND EXISTS (SELECT 1 FROM persons WHERE user_id = NEW.id) THEN
                    RAISE EXCEPTION 'user % has a patient profile; its account kind must stay patient', NEW.id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER users_person_kind_guard BEFORE UPDATE OF account_kind ON users
                FOR EACH ROW EXECUTE FUNCTION users_person_kind_guard();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS users_person_kind_guard ON users');
        Schema::dropIfExists('person_conditions');
        Schema::dropIfExists('person_allergies');
        Schema::dropIfExists('person_identities');
        Schema::dropIfExists('persons');
        DB::unprepared('DROP FUNCTION IF EXISTS persons_user_kind_guard(); DROP FUNCTION IF EXISTS users_person_kind_guard();');
    }
};
