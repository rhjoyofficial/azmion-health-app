<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An alert that is not forgotten (plan-WP-18, "Database first", 018020; decisions 33 to 36).
 *
 * - `not_reached` keeps an alert open, and an alert that a doctor took and then left escalates too (`no_outcome`).
 * - `acknowledged_by`: the doctor who took it first; a take-over changes `assigned_doctor_id` and leaves this name.
 * - `outcome_at`, `outcome_by`, `earlier_outcomes_enc`: who answered and when, and every answer that a later one replaced.
 * - `patient_sms_at`: this alert sent the SMS to the patient's side. `nobody_told_at`: it escalated and the app reached nobody.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE critical_alerts
                ADD COLUMN acknowledged_by uuid NULL,
                ADD COLUMN outcome_at timestamptz(6) NULL,
                ADD COLUMN outcome_by uuid NULL,
                ADD COLUMN earlier_outcomes_enc text NULL,
                ADD COLUMN patient_sms_at timestamptz(6) NULL,
                ADD COLUMN nobody_told_at timestamptz(6) NULL,
                DROP CONSTRAINT critical_alerts_outcome_check,
                DROP CONSTRAINT critical_alerts_escalation_check;
            ALTER TABLE critical_alerts
                ADD CONSTRAINT critical_alerts_outcome_check CHECK (outcome IN ('contacted_patient','advised_emergency','not_reached','false_alarm','other')),
                ADD CONSTRAINT critical_alerts_escalation_check CHECK (escalation IN ('no_shift','not_acknowledged','no_outcome','not_reached')),
                ADD CONSTRAINT critical_alerts_acknowledged_by_check CHECK ((acknowledged_at IS NULL) = (acknowledged_by IS NULL)),
                ADD CONSTRAINT critical_alerts_assigned_check CHECK (acknowledged_by IS NULL OR assigned_doctor_id IS NOT NULL),
                ADD CONSTRAINT critical_alerts_outcome_by_check CHECK (num_nulls(outcome, outcome_at, outcome_by) IN (0, 3)),
                ADD CONSTRAINT critical_alerts_earlier_outcomes_check CHECK (earlier_outcomes_enc IS NULL OR outcome IS NOT NULL),
                ADD CONSTRAINT critical_alerts_told_check CHECK (escalated_at IS NOT NULL OR num_nulls(patient_sms_at, nobody_told_at) = 2),
                ADD CONSTRAINT critical_alerts_acknowledged_by_foreign FOREIGN KEY (acknowledged_by) REFERENCES doctors (id) ON DELETE RESTRICT,
                ADD CONSTRAINT critical_alerts_outcome_by_foreign FOREIGN KEY (outcome_by) REFERENCES users (id) ON DELETE RESTRICT;
            CREATE INDEX critical_alerts_acknowledged_by_index ON critical_alerts (acknowledged_by);
            CREATE INDEX critical_alerts_outcome_by_index ON critical_alerts (outcome_by);
            -- Q: the open alerts of the duty list, their count, and the sweep "taken, and no outcome". The words: AlertOutcome::isFinal().
            CREATE INDEX critical_alerts_open_index ON critical_alerts (raised_at) WHERE outcome IS NULL OR outcome = 'not_reached';
            -- Q: the finished alerts of a shift. Also serves the duty_shift_id foreign key, so its plain index goes.
            CREATE INDEX critical_alerts_shift_index ON critical_alerts (duty_shift_id, raised_at DESC, id DESC);
            DROP INDEX critical_alerts_duty_shift_id_index;
            SQL);
    }

    /** Never fails on data, but "not reached", the earlier outcomes and the first doctor are lost: keep a dump first. */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE critical_alerts
                DROP CONSTRAINT critical_alerts_outcome_check,
                DROP CONSTRAINT critical_alerts_escalation_check,
                DROP CONSTRAINT critical_alerts_acknowledged_by_check,
                DROP CONSTRAINT critical_alerts_assigned_check,
                DROP CONSTRAINT critical_alerts_outcome_by_check,
                DROP CONSTRAINT critical_alerts_earlier_outcomes_check,
                DROP CONSTRAINT critical_alerts_told_check;
            UPDATE critical_alerts SET outcome = 'other' WHERE outcome = 'not_reached';
            UPDATE critical_alerts SET escalation = 'not_acknowledged' WHERE escalation IN ('no_outcome','not_reached');
            CREATE INDEX critical_alerts_duty_shift_id_index ON critical_alerts (duty_shift_id);
            DROP INDEX critical_alerts_open_index, critical_alerts_shift_index, critical_alerts_acknowledged_by_index, critical_alerts_outcome_by_index;
            ALTER TABLE critical_alerts
                ADD CONSTRAINT critical_alerts_outcome_check CHECK (outcome IN ('contacted_patient','advised_emergency','false_alarm','other')),
                ADD CONSTRAINT critical_alerts_escalation_check CHECK (escalation IN ('no_shift','not_acknowledged')),
                DROP COLUMN acknowledged_by, DROP COLUMN outcome_at, DROP COLUMN outcome_by, DROP COLUMN earlier_outcomes_enc,
                DROP COLUMN patient_sms_at, DROP COLUMN nobody_told_at;
            SQL);
    }
};
