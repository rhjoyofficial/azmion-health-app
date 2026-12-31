<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Actions\Emergency;

use App\Core\Audit\AuditContext;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\People\Contracts\SwitchedOffPeople;
use App\Models\User;
use App\Modules\Accounts\Support\OwnSide;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\DoctorPortal\Support\EmergencyNotices;
use App\Modules\DoctorPortal\Support\EmergencyPlace;
use App\Modules\DoctorPortal\Support\EmergencyPlaces;
use App\Modules\DoctorPortal\Support\WorkPermissions;
use App\Modules\DoctorPortal\Support\WorkProblem;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\EmergencyWindows;
use App\Modules\Vault\Support\DutyRoster;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A doctor on duty opens the record of a patient of their shift without the patient's yes (plan-WP-19 decision 22, FR-FND-14, A16). The way
 * around the consent, so everything stands before it: the shift, a patient of that shift, a fresh second step, a reason, and in one
 * transaction the row, the audit row and the notice to somebody else. Reading comes afterwards (ReadInEmergency).
 */
final class OpenEmergencyAccess
{
    public const int REASON_MIN = 20;

    public const int REASON_MAX = 1000;

    public function __construct(
        private readonly DutyRoster $roster,
        private readonly EmergencyPlaces $places,
        private readonly EmergencyWindows $windows,
        private readonly EmergencyNotices $notices,
        private readonly StepUpGate $stepUp,
        private readonly PersonGuard $guard,
        private readonly OwnSide $ownSide,
        private readonly SwitchedOffPeople $people,
        private readonly AuditContext $context,
    ) {}

    /**
     * @return string the access; the one that is open already when this login has one on this person: it does not grow
     *
     * @throws WorkProblem emergency_reason_short (422), emergency_own_side, emergency_nobody_to_tell (409)
     * @throws AuthProblem step_up_required (403)
     */
    public function handle(User $user, EmergencyPlace $place, string $placeId, string $reason): string
    {
        $seat = Gate::forUser($user)->allows(WorkPermissions::EMERGENCY_OPEN) ? $this->roster->seatOf($user) : null;
        if ($seat === null) {
            throw new NotFoundHttpException;
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < self::REASON_MIN || mb_strlen($reason) > self::REASON_MAX) {
            throw new WorkProblem('emergency_reason_short', 422, 'reason');
        }
        if (! $this->stepUp->isFresh()) {
            throw AuthProblem::stepUpRequired();
        }

        return DB::transaction(function () use ($user, $place, $placeId, $reason): string {
            $personId = $this->person($user, $place, $placeId);
            $this->guard->hold($personId);
            // Behind the lock: the shift, the place or the family may have changed while this waited.
            $seat = $this->roster->seatOf($user);
            if ($seat === null || $this->places->personOf($user, $seat, $place, $placeId) !== $personId || $this->people->isOff($personId)) {
                throw new NotFoundHttpException;
            }
            $this->context->setActorRole($seat->isSupervisor ? 'SUP' : 'DUT');
            if ($this->ownSide->is($user, $personId)) {
                throw new WorkProblem('emergency_own_side');
            }
            $open = $this->windows->on($user, $personId);
            if ($open !== null) {
                return $open->id;
            }
            $window = $this->windows->open($user, $seat->isSupervisor ? 'duty_supervisor' : 'duty_doctor', $personId, $place->value, strtolower($placeId), $reason);
            $this->notices->opened($user, $window->id);

            return $window->id;
        }, 3);
    }

    private function person(User $user, EmergencyPlace $place, string $placeId): string
    {
        $seat = $this->roster->seatOf($user);

        return ($seat === null ? null : $this->places->personOf($user, $seat, $place, $placeId)) ?? throw new NotFoundHttpException;
    }
}
