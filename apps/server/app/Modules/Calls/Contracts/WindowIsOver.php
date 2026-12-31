<?php

declare(strict_types=1);

namespace App\Modules\Calls\Contracts;

use App\Models\User;

/** For the request of an older recording (plan-WP-16 decision 36). */
interface WindowIsOver
{
    /** The recording of this consult, when this person stands on the patient's side and can no longer watch it; else null. */
    public function recordingFor(User $user, string $personId, string $consultId): ?string;
}
