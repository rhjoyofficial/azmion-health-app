<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Queue;

use App\Models\User;
use LogicException;

/** The two decisions of the supervisor about a patient whose doctor said yes and nothing happened (plan-WP-12 decision 41). */
final class TakePatientBack
{
    public function intoTheLine(User $supervisor, string $entryId, string $reason): void
    {
        throw new LogicException('WP-12b group G builds this');
    }

    public function notTakenPlace(User $supervisor, string $entryId, string $reason): void
    {
        throw new LogicException('WP-12b group G builds this');
    }
}
