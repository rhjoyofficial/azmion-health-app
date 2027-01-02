<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/** A duty shift is over and closed: who came and went is written, and the rate (plan-WP-11 decision 40). The pay is counted from it (WP-13). */
final readonly class ShiftClosed implements ShouldDispatchAfterCommit
{
    public function __construct(public string $shiftId) {}
}
