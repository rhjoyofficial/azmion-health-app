<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Core\Audit\AuditContext;
use App\Models\User;
use App\Modules\Doctors\Support\ApprovedDoctor;
use App\Modules\Foundation\Support\PermissionSet;
use App\Modules\Vault\Models\CriticalAlert;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Who may see and answer an alert (plan-WP-18 decision 32): a doctor who is on duty now, a supervisor, and the doctor whose name stands on
 * an open alert, also after their own shift. The key alone opens nothing, and every no is the 404 of an unknown id.
 */
final readonly class AlertDesk
{
    public function __construct(private DutyRoster $roster, private PermissionSet $permissions, private AuditContext $audit) {}

    /** Null: neither on duty now nor a supervisor. */
    public function seat(User $user): ?DeskSeat
    {
        if (Gate::forUser($user)->denies(VaultPermissions::ANSWER_ALERT)) {
            return null;
        }
        $seat = $this->roster->seatOf($user);
        if ($seat !== null) {
            return $seat;
        }
        $doctorId = ApprovedDoctor::idOf($user);

        // A supervisor without a shift: at an hour when nobody is on duty the alerts must still be before somebody.
        return $doctorId !== null && in_array('SUP', $this->permissions->rolesFor($user), true) ? new DeskSeat($doctorId, null, true) : null;
    }

    public function seatOrFail(User $user): DeskSeat
    {
        return $this->seat($user) ?? throw new NotFoundHttpException;
    }

    /**
     * The open alerts before this seat: those of the own shift, the escalated ones, and those whose shift is over, so that none leaves
     * every list because a shift ended.
     *
     * @return Builder<CriticalAlert>
     */
    public function openFor(DeskSeat $seat): Builder
    {
        $elsewhere = array_values(array_diff($this->roster->runningShifts(), [$seat->shiftId]));

        return AlertOutcome::open(CriticalAlert::query())
            ->where(fn (Builder $seen) => $seen->whereNotNull('critical_alerts.escalated_at')->orWhereNull('critical_alerts.duty_shift_id')->orWhereNotIn('critical_alerts.duty_shift_id', $elsewhere));
    }

    /** @return Builder<CriticalAlert> the finished ones of the own shift */
    public function closedFor(DeskSeat $seat): Builder
    {
        return CriticalAlert::query()->where('critical_alerts.duty_shift_id', $seat->shiftId)->whereNotNull('critical_alerts.outcome')->where('critical_alerts.outcome', '<>', AlertOutcome::NotReached->value);
    }

    /** The patient of an open alert before this seat, or null: for the emergency access of the DoctorPortal. */
    public function personOfOpen(DeskSeat $seat, string $alertId): ?string
    {
        return $this->openFor($seat)->whereKey($alertId)->first()?->observation()->firstOrFail()->person_id;
    }

    /** One alert for this login, or 404. Whoever gets it reads and acts from here on as what they are at this desk, on the console and in the app: both logs say so. */
    public function find(User $user, string $alertId): CriticalAlert
    {
        $seat = $this->seat($user);
        $alert = $this->seen($user, $seat, $alertId) ?? throw new NotFoundHttpException;
        $this->audit->setActorRole($seat?->isSupervisor === true ? 'SUP' : 'DUT');

        return $alert;
    }

    /**
     * Of the notices: which of these alerts this login could open now. Nothing of them is read, so nothing is logged.
     *
     * @param  list<string>  $alertIds
     * @return list<string>
     */
    public function readable(User $user, array $alertIds): array
    {
        $seat = $alertIds === [] ? null : $this->seat($user);

        return array_values(array_filter($alertIds, fn (string $id): bool => $this->seen($user, $seat, $id) !== null));
    }

    private function seen(User $user, ?DeskSeat $seat, string $alertId): ?CriticalAlert
    {
        $alert = Str::isUuid($alertId) && Gate::forUser($user)->allows(VaultPermissions::ANSWER_ALERT) ? CriticalAlert::query()->find($alertId) : null;

        return $alert !== null && (self::isTheirs($alert, ApprovedDoctor::idOf($user)) || ($seat !== null
            && ($this->openFor($seat)->whereKey($alert->id)->exists() || $this->closedFor($seat)->whereKey($alert->id)->exists()))) ? $alert : null;
    }

    /** The doctor who took it, or took it over, until it is finished. */
    public static function isTheirs(CriticalAlert $alert, ?string $doctorId): bool
    {
        return $doctorId !== null && $alert->assigned_doctor_id === $doctorId && AlertOutcome::isOpen($alert);
    }

    /** Escalated, of a shift that is over, or "not reached": the doctor who has it may be gone, so another may take it over. */
    public function mayBeTakenOver(CriticalAlert $alert): bool
    {
        return $alert->acknowledged_at !== null && AlertOutcome::isOpen($alert)
            && ($alert->escalated_at !== null || $alert->outcome !== null || ! in_array($alert->duty_shift_id, $this->roster->runningShifts(), true));
    }
}
