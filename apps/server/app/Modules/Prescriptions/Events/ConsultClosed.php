<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Events;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Events\Dispatchable;

/** The consult is over, with or without a prescription; sent once, after the commit. No money hangs on it (plan-WP-17 decision 24). */
final readonly class ConsultClosed
{
    use Dispatchable;

    public function __construct(public string $consultId, public CarbonImmutable $closedAt) {}
}
