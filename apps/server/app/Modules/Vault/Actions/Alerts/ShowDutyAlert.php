<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Alerts;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Support\PersonFacts;
use App\Modules\Doctors\Support\ApprovedDoctor;
use App\Modules\Doctors\Support\DoctorDisplayName;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Support\AlertDesk;
use App\Modules\Vault\Support\AlertOutcome;
use App\Modules\Vault\Support\DutyAlert;
use App\Modules\Vault\Support\ShownValue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** One alert with the person it is about, for a doctor at the desk (plan-WP-18 decision 32). Every look stands in the access log. */
final readonly class ShowDutyAlert
{
    public function __construct(
        private AlertDesk $desk,
        private PersonFacts $facts,
        private DoctorDisplayName $names,
        private AccessLogger $access,
    ) {}

    public function handle(User $user, string $alertId): DutyAlert
    {
        $alert = $this->desk->find($user, $alertId);
        $value = $alert->observation()->firstOrFail();
        $person = $this->facts->forDuty($value->person_id);
        $this->access->log($value->person_id, $alert, AccessBasis::StaffPermission);

        $latest = $alert->joined()->first();
        $shown = ShownValue::of($latest === null ? [$value] : [$value, $latest]);
        $seat = $this->desk->seat($user);
        $isMine = AlertDesk::isTheirs($alert, ApprovedDoctor::idOf($user));
        $isOpen = AlertOutcome::isOpen($alert);

        return new DutyAlert(
            alert: $alert,
            value: $shown[0],
            latest: $shown[1] ?? null,
            rule: $alert->rule()->firstOrFail(),
            person: $person,
            age: $person?->birthDate === null ? null : max(0, (int) $person->birthDate->diffInYears(CarbonImmutable::parse(DhakaTime::date($value->observed_at)))),
            doctors: $this->doctors($alert),
            writers: $this->writers($alert),
            isMine: $isMine,
            mayTake: $seat !== null && $isOpen && $alert->acknowledged_at === null,
            mayTakeOver: $seat !== null && ! $isMine && $this->desk->mayBeTakenOver($alert),
            mayWriteOutcome: $isOpen && $alert->acknowledged_at !== null && ($isMine || ($seat !== null && ($seat->isSupervisor || $alert->outcome !== null))),
            mayCall: $isMine && $seat !== null,
        );
    }

    /** @return array<string, string> by doctor id */
    private function doctors(CriticalAlert $alert): array
    {
        $logins = DB::table('doctors')->whereIn('id', array_filter([$alert->acknowledged_by, $alert->assigned_doctor_id]))->pluck('user_id', 'id')->all();
        $names = $this->names->namesFor(array_values(array_filter($logins)));

        return array_filter(array_map(fn (?string $login): ?string => $names[$login ?? ''] ?? null, $logins));
    }

    /** @return array<string, string> by login */
    private function writers(CriticalAlert $alert): array
    {
        return $this->names->namesFor(array_values(array_unique(array_filter([$alert->outcome_by, ...array_column($alert->earlier_outcomes_enc ?? [], 'by')]))));
    }
}
