<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Models\User;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\Consult;
use Illuminate\Support\Collection;

/** Who of a room is there for whom: the doctor, the patient's side, the adult a child needs. */
final class Sides
{
    public function __construct(private readonly MayEnter $mayEnter) {}

    /**
     * The doctor of this consult; not one who had the patient of "a doctor now" before (GiveConsultDoctor).
     *
     * @param  Collection<int, CallParticipant>  $people
     * @return Collection<int, CallParticipant>
     */
    public function doctor(Collection $people): Collection
    {
        return $people->filter(static fn (CallParticipant $one): bool => $one->role === CallRole::Doctor->value && $one->removed_reason !== CallParticipant::OTHER_DOCTOR)->values();
    }

    /**
     * Those who stand for the patient (decision 11). An invited guest alone never counts.
     *
     * @param  Collection<int, CallParticipant>  $people
     * @return Collection<int, CallParticipant>
     */
    public function patient(Collection $people, Consult $consult): Collection
    {
        return $people->filter(function (CallParticipant $one) use ($consult): bool {
            $role = CallRole::tryFrom($one->role);
            // Only a caregiver needs another question, so only a caregiver costs a query.
            $user = $role === CallRole::Caregiver ? User::query()->find($one->user_id) : new User;

            return $role !== null && $user !== null && $this->mayEnter->isPatientSide($user, $role, $consult);
        })->values();
    }

    /**
     * The managing adult a child needs in the room (decision 6).
     *
     * @param  Collection<int, CallParticipant>  $people
     */
    public function hasAdult(Collection $people): bool
    {
        return $people->contains(static fn (CallParticipant $one): bool => $one->role === CallRole::Guardian->value);
    }
}
