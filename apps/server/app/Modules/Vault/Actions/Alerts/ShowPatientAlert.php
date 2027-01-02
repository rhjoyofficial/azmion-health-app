<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Alerts;

use App\Models\User;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Support\AlertOutcome;
use App\Modules\Vault\Support\PatientAlert;
use App\Modules\Vault\Support\ShownValue;
use App\Modules\Vault\Support\VaultAccess;
use App\Modules\Vault\Support\VaultRight;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What the patient's side sees of an alert (plan-WP-18 decision 36): nothing while a doctor is asked and in time, then the words of the
 * medical lead for this danger. It follows its values: who may see neither the first one nor one that joined it finds no alert either.
 */
final readonly class ShowPatientAlert
{
    public function __construct(private VaultAccess $access) {}

    public function handle(User $viewer, string $personId, string $alertId): PatientAlert
    {
        $basis = $this->access->authorize($viewer, $personId, VaultRight::LogValue);
        $alert = Str::isUuid($alertId) ? $this->seen($viewer, $personId)->with('rule')->find($alertId) : null;
        $value = $alert === null ? null : $this->values($viewer, $personId)->where(fn (Builder $its) => $its->where('observations.id', $alert->observation_id)->orWhere('observations.folded_into_alert_id', $alert->id))
            ->orderByRaw('observations.folded_into_alert_id IS NOT NULL')->orderByDesc('observations.created_at')->orderByDesc('observations.id')->first();
        if ($alert === null || $value === null || $alert->rule === null) {
            throw new NotFoundHttpException;
        }
        // The hospitals near by tell where the person lives: a caregiver gets 999 and the helplines, as on the pages of a booking.
        $upazila = $basis === PersonBasis::Caregiver ? null : DB::table('persons')->where('id', $personId)->value('upazila_id');

        return new PatientAlert($alert, ShownValue::of([$value])[0], $alert->rule, is_string($upazila) ? $upazila : null);
    }

    /**
     * Of the notices: which of these alerts of one person the viewer could open now.
     *
     * @param  list<string>  $alertIds
     * @return list<string>
     */
    public function readable(User $viewer, string $personId, array $alertIds): array
    {
        return $this->access->basis($viewer, $personId, VaultRight::LogValue) === null ? []
            : array_values($this->seen($viewer, $personId)->whereKey($alertIds)->pluck('critical_alerts.id')->map(strval(...))->all());
    }

    /** The newest alert that waits for a doctor and has been escalated, for the banner; null also for a reader who may not see alerts. */
    public function waiting(User $viewer, string $personId): ?string
    {
        $basis = $this->access->basis($viewer, $personId, VaultRight::LogValue);

        return $basis === null ? null : AlertOutcome::open($this->seen($viewer, $personId)->whereNotNull('critical_alerts.escalated_at'))->orderByDesc('critical_alerts.raised_at')->orderByDesc('critical_alerts.id')->value('critical_alerts.id');
    }

    /** @return Builder<Observation> the dangerous ones this reader sees */
    private function values(User $viewer, string $personId): Builder
    {
        return $this->access->values($viewer, $personId)->where('observations.is_critical', true);
    }

    /** @return Builder<CriticalAlert> escalated or answered, of a value this reader sees */
    private function seen(User $viewer, string $personId): Builder
    {
        // From the few dangerous values of this person to their alerts, never the other way round: the alerts grow for ever.
        $alerts = $this->values($viewer, $personId)->selectRaw('COALESCE(observations.folded_into_alert_id, (SELECT own.id FROM critical_alerts own WHERE own.observation_id = observations.id))');

        return CriticalAlert::query()->whereIn('critical_alerts.id', $alerts)
            ->where(fn (Builder $told) => $told->whereNotNull('critical_alerts.escalated_at')->orWhere(fn (Builder $done) => $done->whereNotNull('critical_alerts.outcome')->where('critical_alerts.outcome', '<>', AlertOutcome::NotReached->value)));
    }
}
