<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Queue;

use App\Models\User;
use LogicException;

/** The supervisor sends an offer to a doctor who is free (plan-WP-12 decision 40). The doctor still says yes or no. */
final class OfferByHand
{
    public function handle(User $supervisor, string $entryId, string $doctorId, string $reason): void
    {
        throw new LogicException('WP-12b group G builds this');
    }
}
