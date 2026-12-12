<?php

declare(strict_types=1);

namespace App\Core\Time;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;

/** Real time, in UTC. Goes through Laravel's Date so a TestClock also moves model timestamps. */
final class SystemClock implements Clock
{
    public function now(): CarbonImmutable
    {
        return CarbonImmutable::instance(Date::now())->utc();
    }
}
