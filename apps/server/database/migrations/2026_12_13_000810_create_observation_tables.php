<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M07 health record vault, part 2 (spec/02 section 8, FR-VLT-07 to 09, RT-25, RT-35): observations,
 * critical_value_rules, critical_alerts.
 * - Lab values and critical limits are numeric(14,4) (plan-WP-04 decision 11; they are not money).
 * - critical_value_rules is rule data (plan-WP-04 decision 6, review item R8): the shared core_rule_entry_guard()
 *   (2026_12_13_000590) refuses INSERT, UPDATE and DELETE unless the rule set is a draft of kind 'critical_values';
 *   TRUNCATE is refused by core_refuse_change(). A plain TRUNCATE is stopped earlier by PostgreSQL itself, because
 *   critical_alerts references the table; TRUNCATE ... CASCADE reaches the trigger.
 * - A follow-up booking named by an alert must name that alert back (review item R9): composite FK
 *   critical_alerts (followup_booking_id, id) -> bookings (id, critical_alert_id), over a new
 *   bookings_id_critical_alert_unique UNIQUE (id, critical_alert_id) added to the WP-03 table here (dropped in
 *   down()). The composite FK is the spec's "FK bookings" for followup_booking_id. The reverse FK
 *   bookings.critical_alert_id -> critical_alerts is added by the lead in 001100 with the other WP-03 pending FKs.
 * - critical_alerts.doctor_chat_id points at a WP-05 table (plan-WP-04 decision 1): plain indexed uuid.
 * - duty_shift_id and assigned_doctor_id are RESTRICT (shifts and doctors are never deleted, only ended).
 * Departures from spec/02 (extra guards, each tested):
 * - observations_ref_range_check: ref_low <= ref_high when both are given.
 * - critical_value_rules_limits_order_check: low_critical < high_critical when both are given.
 * - critical_alerts_escalation_pair_check: escalated_at and escalation are set together.
 * - critical_alerts_outcome_ack_check: an outcome needs an acknowledgement; outcome_note_enc needs an outcome.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('observations', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            // Indexed by observations_person_code_index below.
            $table->foreignUuid('person_id')->constrained('persons')->restrictOnDelete();
            $table->text('code');
            $table->text('label');
            $table->decimal('value_num', 14, 4)->nullable();
            $table->text('value_text')->nullable();
            $table->text('unit')->nullable();
            $table->decimal('ref_low', 14, 4)->nullable();
            $table->decimal('ref_high', 14, 4)->nullable();
            $table->text('source');
            $table->foreignUuid('vault_item_id')->nullable()->index()->constrained('vault_items')->restrictOnDelete();
            $table->timestampTz('observed_at', 6);
            $table->foreignUuid('entered_by')->index()->constrained('users')->restrictOnDelete();
            $table->boolean('is_critical')->default(false);
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('critical_value_rules', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            // Indexed by the UNIQUE below.
            $table->foreignUuid('rule_set_id')->constrained('rule_sets')->restrictOnDelete();
            $table->text('code');
            $table->text('unit');
            $table->decimal('low_critical', 14, 4)->nullable();
            $table->decimal('high_critical', 14, 4)->nullable();
            $table->text('message_bn');
            $table->text('message_en');
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));

            $table->unique(['rule_set_id', 'code', 'unit']);
        });

        Schema::create('critical_alerts', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('observation_id')->unique()->constrained('observations')->restrictOnDelete();
            $table->foreignUuid('rule_id')->index()->constrained('critical_value_rules')->restrictOnDelete();
            $table->timestampTz('raised_at', 6);
            $table->foreignUuid('duty_shift_id')->nullable()->index()->constrained('duty_shifts')->restrictOnDelete();
            $table->foreignUuid('assigned_doctor_id')->nullable()->index()->constrained('doctors')->restrictOnDelete();
            $table->timestampTz('acknowledged_at', 6)->nullable();
            $table->text('outcome')->nullable();
            $table->text('outcome_note_enc')->nullable();
            // FK doctor_chats comes with WP-05 (plan-WP-04 decision 1).
            $table->uuid('doctor_chat_id')->nullable()->index();
            // Composite FK with id to bookings (id, critical_alert_id) below; this index leads with its first column.
            $table->uuid('followup_booking_id')->nullable()->index();
            $table->timestampTz('escalated_at', 6)->nullable();
            $table->text('escalation')->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE observations
                ADD CONSTRAINT observations_value_check CHECK (value_num IS NOT NULL OR value_text IS NOT NULL),
                ADD CONSTRAINT observations_source_check CHECK (source IN ('report','wellness','partner_lab','ocr','doctor')),
                ADD CONSTRAINT observations_ref_range_check CHECK (ref_low IS NULL OR ref_high IS NULL OR ref_low <= ref_high);
            -- Q: chart of one value over time (also serves the person_id foreign key).
            CREATE INDEX observations_person_code_index ON observations (person_id, code, observed_at);

            ALTER TABLE critical_value_rules
                ADD CONSTRAINT critical_value_rules_limits_check CHECK (low_critical IS NOT NULL OR high_critical IS NOT NULL),
                ADD CONSTRAINT critical_value_rules_limits_order_check CHECK (
                    low_critical IS NULL OR high_critical IS NULL OR low_critical < high_critical);
            CREATE TRIGGER critical_value_rules_entry_guard BEFORE INSERT OR UPDATE OR DELETE ON critical_value_rules
                FOR EACH ROW EXECUTE FUNCTION core_rule_entry_guard('critical_values');
            CREATE TRIGGER critical_value_rules_no_truncate BEFORE TRUNCATE ON critical_value_rules
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            ALTER TABLE bookings ADD CONSTRAINT bookings_id_critical_alert_unique UNIQUE (id, critical_alert_id);

            ALTER TABLE critical_alerts
                ADD CONSTRAINT critical_alerts_outcome_check CHECK (outcome IN
                    ('contacted_patient','advised_emergency','false_alarm','other')),
                ADD CONSTRAINT critical_alerts_escalation_check CHECK (escalation IN ('no_shift','not_acknowledged')),
                ADD CONSTRAINT critical_alerts_escalation_pair_check CHECK ((escalated_at IS NULL) = (escalation IS NULL)),
                ADD CONSTRAINT critical_alerts_outcome_ack_check CHECK (
                    (outcome IS NULL OR acknowledged_at IS NOT NULL) AND (outcome_note_enc IS NULL OR outcome IS NOT NULL)),
                -- RT-25: the follow-up booking must be this alert's own booking (it names the alert back).
                ADD CONSTRAINT critical_alerts_followup_booking_id_foreign FOREIGN KEY (followup_booking_id, id)
                    REFERENCES bookings (id, critical_alert_id) ON DELETE RESTRICT;
            -- Q: duty doctor alert list.
            CREATE INDEX critical_alerts_unacknowledged_index ON critical_alerts (acknowledged_at) WHERE acknowledged_at IS NULL;
            -- Q: escalation job.
            CREATE INDEX critical_alerts_escalation_index ON critical_alerts (raised_at)
                WHERE acknowledged_at IS NULL AND escalated_at IS NULL;
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('critical_alerts');
        DB::unprepared('ALTER TABLE bookings DROP CONSTRAINT IF EXISTS bookings_id_critical_alert_unique');
        // The triggers go with the table; core_rule_entry_guard() and core_refuse_change() are shared and stay.
        Schema::dropIfExists('critical_value_rules');
        Schema::dropIfExists('observations');
    }
};
