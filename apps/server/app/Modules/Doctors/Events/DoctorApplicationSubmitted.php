<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/** An application was sent in, the first time or again (plan-WP-11 decision 12). Ids only, never a name or a number. */
final readonly class DoctorApplicationSubmitted implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $doctorId,
    ) {}
}
