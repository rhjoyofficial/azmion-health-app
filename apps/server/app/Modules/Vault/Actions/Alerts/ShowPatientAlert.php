<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Alerts;

use App\Models\User;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Vault\Models\CriticalAlert;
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
 * medical lead for this danger. It follows its value: who may not see the paper finds no alert either.
 */
final readonly class ShowPatientAlert
{
    public function __construct(private VaultAccess $access) {}

    public function handle(User $viewer, string $personId, string $alertId): PatientAlert
    {
        $basis = $this->access->authorize($viewer, $personId, VaultRight::LogValue);
        $alert = Str::isUuid($alertId) ? $this->seen($viewer, $personId)->with(['observation', 'rule'])->find($alertId) : null;
        if ($alert === null || $alert->observation === null || $alert->rule === null) {
            throw new NotFoundHttpException;
        }
        // The hospitals near by tell where the person lives: a caregiver gets 999 and the helplines, as on the pages of a booking.
        $upazila = $basis === PersonBasis::Caregiver ? null : DB::table('persons')->where('id', $personId)->value('upazila_id');

        return new PatientAlert($alert, ShownValue::of([$alert->observation])[0], $alert->rule, is_string($upazila) ? $upazila : null);
    }

    /** The newest alert that waits for a doctor and has been escalated, for the banner; null also for a reader who may not see alerts. */
    public function waiting(User $viewer, string $personId): ?string
    {
        $basis = $this->access->basis($viewer, $personId, VaultRight::LogValue);

        return $basis === null ? null : AlertOutcome::open($this->seen($viewer, $personId)->whereNotNull('critical_alerts.escalated_at'))->orderByDesc('critical_alerts.raised_at')->orderByDesc('critical_alerts.id')->value('critical_alerts.id');
    }

    /** @return Builder<CriticalAlert> escalated or answered, of a value this reader sees */
    private function seen(User $viewer, string $personId): Builder
    {
        return CriticalAlert::query()->whereIn('critical_alerts.observation_id', $this->access->values($viewer, $personId)->where('observations.is_critical', true)->select('observations.id'))
            ->where(fn (Builder $told) => $told->whereNotNull('critical_alerts.escalated_at')->orWhere(fn (Builder $done) => $done->whereNotNull('critical_alerts.outcome')->where('critical_alerts.outcome', '<>', AlertOutcome::NotReached->value)));
    }
}
