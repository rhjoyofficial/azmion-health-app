<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * The doctor became bookable or stopped being it (decision 24). RecomputeBookability answers what it did and sends
 * nothing: the Action that called it sends this event when `was` and `is` differ.
 */
final readonly class DoctorBookabilityChanged implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $doctorId,
        public bool $isBookable,
    ) {}
}
