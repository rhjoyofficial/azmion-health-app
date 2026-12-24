<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/** `doctors.status` moved (decisions 7 and 23), told after the commit. */
final readonly class DoctorStatusChanged implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $doctorId,
        public string $from,
        public string $to,
    ) {}
}
