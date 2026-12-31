<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The call in the app after a dangerous value (plan-WP-19 decision 21): the outcome `called_in_app`, which names the consult of that call.
 * One consult for one alert needs no index of its own: the key (followup_booking_id, id) lets an alert name only a booking that names it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '5s';
            ALTER TABLE critical_alerts
                DROP CONSTRAINT critical_alerts_outcome_check,
                ADD CONSTRAINT critical_alerts_outcome_check CHECK (outcome IN
                    ('contacted_patient','called_in_app','advised_emergency','not_reached','false_alarm','other')),
                ADD CONSTRAINT critical_alerts_called_check CHECK (outcome <> 'called_in_app' OR followup_booking_id IS NOT NULL);
            SQL);
    }

    /** Refuses while an alert has the new word: no old word says that the talk was in the app. */
    public function down(): void
    {
        $ids = array_column(DB::select("SELECT id FROM critical_alerts WHERE outcome = 'called_in_app' ORDER BY id"), 'id');
        if ($ids !== []) {
            throw new RuntimeException(sprintf('2026_12_31_019030 stops: alerts with a call in the app. %d row(s): %s.', count($ids), implode(', ', $ids)));
        }
        DB::unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '5s';
            ALTER TABLE critical_alerts
                DROP CONSTRAINT critical_alerts_called_check,
                DROP CONSTRAINT critical_alerts_outcome_check,
                ADD CONSTRAINT critical_alerts_outcome_check CHECK (outcome IN ('contacted_patient','advised_emergency','not_reached','false_alarm','other'));
            SQL);
    }
};
