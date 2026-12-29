<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Queue;

use App\Models\User;
use LogicException;

/** The duty doctor says no: this doctor is not asked again for this patient, and the next one is asked at once. */
final class DeclineOffer
{
    public function handle(User $user, string $entryId): void
    {
        throw new LogicException('WP-12b group G builds this');
    }
}
