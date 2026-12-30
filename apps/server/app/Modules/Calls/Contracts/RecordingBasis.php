<?php

declare(strict_types=1);

namespace App\Modules\Calls\Contracts;

/** The case behind which staff may open a recording (plan-WP-16 decision 33). The Admin module knows the cases and binds this. */
interface RecordingBasis
{
    /** Is a quality review of this consult handed out and not done? */
    public function reviewIsOpen(string $consultId): bool;
}
