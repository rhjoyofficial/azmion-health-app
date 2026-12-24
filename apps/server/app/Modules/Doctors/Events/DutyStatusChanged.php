<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/** The duty status of one seat changed (decision 44). WP-12 routes a waiting offer again; WP-19 shows it on the board. */
final readonly class DutyStatusChanged implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $memberId,
        public string $from,
        public string $to,
    ) {}
}
