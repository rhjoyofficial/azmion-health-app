<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Models\User;
use App\Modules\Calls\Contracts\WindowIsOver;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\Recording;

/** MayWatch, asked from outside: who may no longer watch, and could before. */
final class RecordingsPast implements WindowIsOver
{
    public function __construct(private readonly MayWatch $may) {}

    public function recordingFor(User $user, string $personId, string $consultId): ?string
    {
        $recording = Recording::query()->whereIn('consult_id', Consult::query()->whereKey($consultId)->where('person_id', $personId)->select('id'))->first();

        return $recording !== null && $this->may->isPatientSide($user, $recording) && $this->may->asPatientSide($user, $recording) === null ? $recording->id : null;
    }
}
