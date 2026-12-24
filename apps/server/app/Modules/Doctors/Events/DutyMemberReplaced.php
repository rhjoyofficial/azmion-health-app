<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/** A shift swap or a give-up was approved, always before the shift starts (decision 45). WP-12 tells the patients. */
final readonly class DutyMemberReplaced implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $shiftId,
        public string $fromDoctorId,
        public string $toDoctorId,
    ) {}
}
