<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/** A duty shift was published: from now on its doctors see it and it counts (decision 40). */
final readonly class ShiftPublished implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $shiftId,
    ) {}
}
