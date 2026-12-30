<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Alerts;

use App\Core\Audit\AuditLogger;
use App\Core\People\Contracts\SwitchedOffPeople;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Vault\Events\CriticalAlertEscalated;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Support\AlertNotices;
use App\Modules\Vault\Support\AlertReceivers;
use App\Modules\Vault\Support\EscalationReason;
use App\Modules\Vault\Support\SmsOfThisRun;
use Illuminate\Support\Facades\DB;

/**
 * Says to the patient's side that no doctor has answered (plan-WP-18 decisions 34 to 36). The mark on the alert and the notices in the app
 * commit together; the caller holds the person and the alert.
 */
final class EscalateAlert
{
    public function __construct(
        private readonly AlertReceivers $receivers,
        private readonly AlertNotices $notices,
        private readonly SwitchedOffPeople $off,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  SmsOfThisRun|null  $run  the run of the command, which texts a login once about a person
     * @return list<string> the logins that get an SMS
     */
    public function handle(CriticalAlert $alert, Observation $value, EscalationReason $reason, ?SmsOfThisRun $run = null): array
    {
        $now = $this->clock->now();
        $alert->update(['escalated_at' => $now, 'escalation' => $reason->value]);
        $this->audit->audit('vault.alert.escalated', $alert, after: ['escalation_type' => $reason->value]);

        // Nothing leaves for a person who is switched off (CR-28); the notice waits in the app for their return.
        $maySms = ! $this->off->isOff($value->person_id) && ! ($reason === EscalationReason::NoShift && $this->wasTextedJustNow($alert, $value->person_id));
        [$isTold, $texted] = [false, []];
        foreach ($this->receivers->of($value) as $user) {
            $told = $this->notices->escalated($user, $alert, $value, $maySms && $run?->has($user->id, $value->person_id) !== true);
            $isTold = $isTold || $told['isTold'];
            if ($told['hasSms']) {
                $texted[] = $user->id;
            }
        }
        if ($texted !== []) {
            $alert->update(['patient_sms_at' => $now]);
        }
        if (! $isTold) {
            $alert->update(['nobody_told_at' => $now]);
            $this->audit->audit('vault.alert.nobody_told', $alert);
        }
        $alertId = $alert->id;
        DB::afterCommit(static fn () => CriticalAlertEscalated::dispatch($alertId, $reason));

        return $texted;
    }

    /** Only for an alert that was born escalated: the answer to the save has just shown the whole emergency block. */
    private function wasTextedJustNow(CriticalAlert $alert, string $personId): bool
    {
        return CriticalAlert::query()->whereKeyNot($alert->id)->where('patient_sms_at', '>', $this->clock->now()->subMinutes($this->settings->int('alerts.critical_fold_minutes')))
            ->whereIn('observation_id', Observation::query()->select('id')->where('person_id', $personId)->where('is_critical', true))->exists();
    }
}
