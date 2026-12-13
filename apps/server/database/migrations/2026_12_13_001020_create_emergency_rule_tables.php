<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M09 emergency rule data (spec/02 section 10, FR-NTF-07, FR-NTF-08, FR-BKG-11, BR-10, FR-AIP-05, A15): helplines,
 * hospitals, danger_signs. Each row is an entry of a rule set (spec/08 section 3.2) of the matching kind.
 * - Rule-data freeze (plan-WP-04 decision 6, review R8): each table attaches the shared core_rule_entry_guard()
 *   (2026_12_13_000590) as a BEFORE INSERT OR UPDATE OR DELETE row trigger with its rule set kind, so an entry is
 *   written, changed or removed only while its rule set is a draft of that kind; TRUNCATE is refused by a
 *   statement trigger (core_refuse_change()).
 * - helplines.area_id, hospitals.upazila_id and hospitals.partner_id point at WP-05 tables (areas, partners):
 *   plain indexed uuids (decision 1), FKs come with WP-05.
 * - hospitals.lat/lng are numeric(9,6) (decision 11).
 * Departures (extra CHECKs, each tested):
 * - helplines_scope_area_check: a national helpline names no area; a district or upazila helpline names one.
 * - hospitals_lat_check, hospitals_lng_check: real coordinates; hospitals_position_check: both or neither.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('helplines', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            // Indexed by helplines_rule_set_sort_index below.
            $table->foreignUuid('rule_set_id')->constrained('rule_sets')->restrictOnDelete();
            $table->text('name_en');
            $table->text('name_bn');
            $table->text('number');
            $table->text('scope');
            $table->uuid('area_id')->nullable()->index();
            $table->text('available')->nullable();
            $table->smallInteger('sort');
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('hospitals', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            // Indexed by hospitals_upazila_list_index below.
            $table->foreignUuid('rule_set_id')->constrained('rule_sets')->restrictOnDelete();
            // Indexed now so the WP-05 foreign key to areas finds its index.
            $table->uuid('upazila_id')->index();
            $table->text('name_en');
            $table->text('name_bn');
            $table->text('kind');
            $table->text('phone')->nullable();
            $table->text('address')->nullable();
            $table->boolean('has_emergency');
            $table->decimal('lat', 9, 6)->nullable();
            $table->decimal('lng', 9, 6)->nullable();
            $table->uuid('partner_id')->nullable()->index();
            $table->smallInteger('sort');
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('danger_signs', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            // Served by danger_signs_rule_set_code_unique below.
            $table->foreignUuid('rule_set_id')->constrained('rule_sets')->restrictOnDelete();
            $table->text('code');
            $table->text('label_bn');
            $table->text('label_en');
            $table->text('applies_to');
            $table->rawColumn('ai_trigger_phrases_bn', 'text[]')->default(DB::raw("'{}'::text[]"));
            $table->rawColumn('ai_trigger_phrases_en', 'text[]')->default(DB::raw("'{}'::text[]"));
            $table->text('action');
            $table->smallInteger('sort');
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE helplines
                ADD CONSTRAINT helplines_scope_check CHECK (scope IN ('national','district','upazila')),
                ADD CONSTRAINT helplines_scope_area_check CHECK ((scope = 'national') = (area_id IS NULL));
            -- Q: helpline list of a rule set in screen order (also serves the rule_set_id foreign key).
            CREATE INDEX helplines_rule_set_sort_index ON helplines (rule_set_id, sort);

            ALTER TABLE hospitals
                ADD CONSTRAINT hospitals_kind_check CHECK (kind IN
                    ('upazila_health_complex','district_hospital','medical_college','private','clinic')),
                ADD CONSTRAINT hospitals_lat_check CHECK (lat BETWEEN -90 AND 90),
                ADD CONSTRAINT hospitals_lng_check CHECK (lng BETWEEN -180 AND 180),
                ADD CONSTRAINT hospitals_position_check CHECK ((lat IS NULL) = (lng IS NULL));
            -- Q: emergency screen list for the patient's upazila (also serves the rule_set_id foreign key).
            CREATE INDEX hospitals_upazila_list_index ON hospitals (rule_set_id, upazila_id, sort);

            ALTER TABLE danger_signs
                ADD CONSTRAINT danger_signs_applies_to_check CHECK (applies_to IN
                    ('all','child','adult','pregnancy','elderly')),
                ADD CONSTRAINT danger_signs_action_check CHECK (action IN ('emergency_first','duty_doctor_now')),
                ADD CONSTRAINT danger_signs_rule_set_code_unique UNIQUE (rule_set_id, code);

            CREATE TRIGGER helplines_rule_entry_guard BEFORE INSERT OR UPDATE OR DELETE ON helplines
                FOR EACH ROW EXECUTE FUNCTION core_rule_entry_guard('helplines');
            CREATE TRIGGER helplines_no_truncate BEFORE TRUNCATE ON helplines
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            CREATE TRIGGER hospitals_rule_entry_guard BEFORE INSERT OR UPDATE OR DELETE ON hospitals
                FOR EACH ROW EXECUTE FUNCTION core_rule_entry_guard('hospitals');
            CREATE TRIGGER hospitals_no_truncate BEFORE TRUNCATE ON hospitals
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            CREATE TRIGGER danger_signs_rule_entry_guard BEFORE INSERT OR UPDATE OR DELETE ON danger_signs
                FOR EACH ROW EXECUTE FUNCTION core_rule_entry_guard('danger_signs');
            CREATE TRIGGER danger_signs_no_truncate BEFORE TRUNCATE ON danger_signs
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();
            SQL);
    }

    public function down(): void
    {
        // Dropping a table drops its triggers; the trigger functions are shared (000590, 000010) and stay.
        Schema::dropIfExists('danger_signs');
        Schema::dropIfExists('hospitals');
        Schema::dropIfExists('helplines');
    }
};
