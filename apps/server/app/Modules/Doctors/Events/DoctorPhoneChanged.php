<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Events;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/** An admin changed the number of a doctor login (decision 50). With the flag set WP-13 holds the payouts. No number here. */
final readonly class DoctorPhoneChanged implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $doctorId,
        public CarbonImmutable $changedAt,
        public bool $withSecondStepReset,
    ) {}
}
