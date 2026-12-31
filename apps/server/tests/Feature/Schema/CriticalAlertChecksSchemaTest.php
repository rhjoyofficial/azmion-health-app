<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Vault\Models\CriticalAlert;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * Migration 018020 (plan-WP-18, "Database first"): an alert that nobody answered, that somebody took and then left, or whose patient was
 * not reached, and who answered what.
 */

function criticalAlertChecksMigration(): Migration
{
    return require database_path('migrations/2026_12_30_018020_widen_critical_alert_checks.php');
}

/** Migration 019030 (plan-WP-19 decision 21): the call in the app after an alert. */
function alertCallsMigration(): Migration
{
    return require database_path('migrations/2026_12_31_019030_alert_calls.php');
}

it('names a call in the app only with the consult of that call, and one consult for one alert', function (): void {
    schemaRefuses(fn () => CriticalAlert::factory()->handled()->create(['outcome' => 'called_in_app']), 'critical_alerts_called_check');
    schemaAccepts(function (): void {
        $alert = CriticalAlert::factory()->handled()->create();
        $booking = Booking::factory()->create(['kind' => 'alert_followup', 'slot_id' => null, 'critical_alert_id' => $alert->id]);
        $alert->update(['outcome' => 'called_in_app', 'followup_booking_id' => $booking->id]);
    });
});

it('does not go down while an alert says that its patient was called in the app', function (): void {
    $alert = CriticalAlert::factory()->handled()->create();
    $booking = Booking::factory()->create(['kind' => 'alert_followup', 'slot_id' => null, 'critical_alert_id' => $alert->id]);
    $alert->update(['outcome' => 'called_in_app', 'followup_booking_id' => $booking->id]);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    expect(fn () => alertCallsMigration()->down())->toThrow(RuntimeException::class, $alert->id);
});

it('refuses half an answer', function (Closure $values, string $constraint): void {
    $values = $values();

    schemaRefuses(fn () => CriticalAlert::factory()->create($values), $constraint);
})->with([
    'taken by nobody' => [fn (): array => ['acknowledged_at' => now()], 'critical_alerts_acknowledged_by_check'],
    'a doctor who took it at no time' => [fn (): array => ['acknowledged_by' => $id = Doctor::factory()->create()->id, 'assigned_doctor_id' => $id], 'critical_alerts_acknowledged_by_check'],
    'taken, and in nobody\'s hands' => [fn (): array => ['acknowledged_at' => now(), 'acknowledged_by' => Doctor::factory()->create()->id], 'critical_alerts_assigned_check'],
    'an outcome at no time' => [fn (): array => [...criticalAlertTaken(), 'outcome' => 'other', 'outcome_by' => User::factory()->create()->id], 'critical_alerts_outcome_by_check'],
    'an outcome of nobody' => [fn (): array => [...criticalAlertTaken(), 'outcome' => 'other', 'outcome_at' => now()], 'critical_alerts_outcome_by_check'],
    'the time of an outcome that is not there' => [fn (): array => [...criticalAlertTaken(), 'outcome_at' => now()], 'critical_alerts_outcome_by_check'],
    'earlier outcomes before the first one' => [fn (): array => [...criticalAlertTaken(), 'earlier_outcomes_enc' => [['outcome' => 'other']]], 'critical_alerts_earlier_outcomes_check'],
    'an SMS about an alert that did not escalate' => [fn (): array => ['patient_sms_at' => now()], 'critical_alerts_told_check'],
    'nobody told, and it did not escalate' => [fn (): array => ['nobody_told_at' => now()], 'critical_alerts_told_check'],
    'a doctor who is not there' => [fn (): array => [...criticalAlertTaken(), 'acknowledged_by' => (string) Str::uuid7()], 'critical_alerts_acknowledged_by_foreign'],
]);

/** @return array<string, mixed> the columns of an alert that a doctor has taken */
function criticalAlertTaken(): array
{
    $doctor = Doctor::factory()->create()->id;

    return ['acknowledged_at' => now(), 'acknowledged_by' => $doctor, 'assigned_doctor_id' => $doctor];
}

it('takes every outcome and every reason to escalate', function (): void {
    schemaAccepts(function (): void {
        foreach (['contacted_patient', 'advised_emergency', 'not_reached', 'false_alarm', 'other'] as $outcome) {
            CriticalAlert::factory()->handled()->create(['outcome' => $outcome]);
        }
        foreach (['no_shift', 'not_acknowledged', 'no_outcome', 'not_reached'] as $reason) {
            CriticalAlert::factory()->create(['escalated_at' => now(), 'escalation' => $reason, 'patient_sms_at' => now(), 'nobody_told_at' => now()]);
        }
    });
});

it('keeps the earlier outcomes encrypted and reads them back as a list', function (): void {
    $alert = CriticalAlert::factory()->handled()->create(['earlier_outcomes_enc' => [['outcome' => 'not_reached', 'note' => 'The neighbour says she is at the hospital']]]);

    expect((string) DB::table('critical_alerts')->where('id', $alert->id)->value('earlier_outcomes_enc'))->not->toContain('neighbour')
        ->and($alert->fresh()?->earlier_outcomes_enc[0]['note'])->toBe('The neighbour says she is at the hospital');
});

it('goes down with alerts that only the new words can name, and up again', function (): void {
    $alert = CriticalAlert::factory()->handled()->create(['outcome' => 'not_reached', 'escalated_at' => now(), 'escalation' => 'not_reached']);
    $left = CriticalAlert::factory()->create(['escalated_at' => now(), 'escalation' => 'no_outcome']);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    alertCallsMigration()->down();
    criticalAlertChecksMigration()->down();
    expect(DB::table('critical_alerts')->where('id', $alert->id)->first(['outcome', 'escalation']))->toEqual((object) ['outcome' => 'other', 'escalation' => 'not_acknowledged'])
        ->and(DB::table('critical_alerts')->where('id', $left->id)->value('escalation'))->toBe('not_acknowledged')
        ->and(Schema::hasColumns('critical_alerts', ['acknowledged_by']))->toBeFalse();

    DB::table('critical_alerts')->delete();
    criticalAlertChecksMigration()->up();
    alertCallsMigration()->up();
    expect(Schema::hasColumns('critical_alerts', ['acknowledged_by', 'outcome_at', 'outcome_by', 'earlier_outcomes_enc', 'patient_sms_at', 'nobody_told_at']))->toBeTrue();
});
