<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Support;

use App\Models\User;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\BesideTheCall;
use App\Modules\Calls\Support\MayEnter;

/**
 * Another doctor has the patient now, and sees what was sent to the first one: the side of the patient is told so, and since when. Not
 * before that doctor may read it: while nobody has the patient, and while they have not said yes after a pass, there is nothing to tell.
 */
final class TakenOver
{
    public function __construct(private readonly MayEnter $mayEnter, private readonly BesideTheCall $beside, private readonly CallNames $names) {}

    /** @return array{name: string, at: string}|null */
    public function of(User $reader, Consult $consult, CallRole $role): ?array
    {
        if ($consult->doctor_id === null || $consult->doctor_changed_at === null
            || ! $this->mayEnter->isPatientSide($reader, $role, $consult) || ! $this->beside->mayRead($consult, CallRole::Doctor)) {
            return null;
        }
        $doctor = $this->names->doctor($consult->doctor_id);

        return $doctor['name'] === null ? null : ['name' => trim("{$doctor['title']} {$doctor['name']}"), 'at' => $consult->doctor_changed_at->toIso8601ZuluString()];
    }
}
