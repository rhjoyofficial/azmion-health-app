<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Alerts;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Vault\Events\CriticalAlertRaised;
use App\Modules\Vault\Jobs\TellCriticalAlertJob;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\CriticalValueRule;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Support\AlertOutcome;
use App\Modules\Vault\Support\DangerAnswer;
use App\Modules\Vault\Support\DutyRoster;
use App\Modules\Vault\Support\EscalationReason;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Puts a dangerous value before the doctors on duty (plan-WP-18 decisions 28 and 30), in the transaction that saves the value and behind the
 * lock of the person. It joins an alert of the same kind that still waits; in every other case it gets an alert of its own.
 */
final class RaiseCriticalAlert
{
    public function __construct(
        private readonly DutyRoster $roster,
        private readonly EscalateAlert $escalate,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @return CriticalAlert|null null: no doctor is told, and the value says so */
    public function handle(Observation $value, CriticalValueRule $rule): ?CriticalAlert
    {
        $waiting = $this->joinWaiting($value);
        if ($waiting !== null) {
            return $waiting;
        }
        if ($this->isCoolingDown($value)) {
            $value->update(['danger_check' => DangerAnswer::NotSent->value]);

            return null;
        }
        $shiftId = $this->roster->shiftNow();
        $alert = CriticalAlert::query()->create(['observation_id' => $value->id, 'rule_id' => $rule->id, 'raised_at' => $this->clock->now(), 'duty_shift_id' => $shiftId]);
        $this->audit->audit('vault.alert.raised', $alert, after: ['duty_shift_id' => $shiftId]);
        if ($shiftId === null) {
            $this->escalate->handle($alert, $value, EscalationReason::NoShift);

            return $alert;
        }
        $this->tell($alert, $value);
        $alertId = $alert->id;
        DB::afterCommit(static fn () => CriticalAlertRaised::dispatch($alertId, $shiftId));

        return $alert;
    }

    /**
     * Ten typed values must not call the doctors ten times. The conditions are asked again in the write itself: a doctor who takes the
     * alert in the same instant has read the old value only, so this one needs an alert of its own.
     */
    private function joinWaiting(Observation $value): ?CriticalAlert
    {
        $since = $this->clock->now()->subMinutes($this->settings->int('alerts.critical_fold_minutes'));
        $alertId = $this->sameKind($value)->whereNull('acknowledged_at')->whereNull('escalated_at')->where('raised_at', '>', $since)
            ->orderByDesc('raised_at')->orderByDesc('id')->value('id');
        if (! is_string($alertId) || DB::update('UPDATE critical_alerts SET updated_at = updated_at WHERE id = ? AND acknowledged_at IS NULL AND escalated_at IS NULL', [$alertId]) === 0) {
            return null;
        }
        $alert = CriticalAlert::query()->findOrFail($alertId);
        $value->update(['folded_into_alert_id' => $alert->id]);
        $this->tell($alert, $value);

        return $alert;
    }

    /** The minutes after "false alarm"; 0 in the settings: never. */
    private function isCoolingDown(Observation $value): bool
    {
        $minutes = $this->settings->int('alerts.false_alarm_cooling_minutes');

        return $minutes > 0 && $this->sameKind($value)->where('outcome', AlertOutcome::FalseAlarm->value)->where('outcome_at', '>', $this->clock->now()->subMinutes($minutes))->exists();
    }

    /** @return Builder<CriticalAlert> */
    private function sameKind(Observation $value): Builder
    {
        return CriticalAlert::query()->whereIn('observation_id', Observation::query()->select('id')->where('person_id', $value->person_id)->where('code', $value->code));
    }

    private function tell(CriticalAlert $alert, Observation $value): void
    {
        TellCriticalAlertJob::dispatch($alert->id, $value->id)->afterCommit();
    }
}
