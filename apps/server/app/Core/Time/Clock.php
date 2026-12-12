<?php

declare(strict_types=1);

namespace App\Core\Time;

use Carbon\CarbonImmutable;

/**
 * The one source of "now" (spec/01 section 6.1). Every time rule asks the Clock, never now() or time(),
 * so tests can set and move time (FR-ACC-05, FR-BKG-12, FR-FND-09, FR-CALL-09). Always UTC.
 */
interface Clock
{
    public function now(): CarbonImmutable;
}
