<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/** An application was approved and the doctor holds the role DOC (decision 22). */
final readonly class DoctorApproved implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $doctorId,
        public string $approvedBy,
    ) {}
}
