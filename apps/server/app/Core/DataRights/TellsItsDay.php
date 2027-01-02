<?php

declare(strict_types=1);

namespace App\Core\DataRights;

use Carbon\CarbonImmutable;

/** A blocker that can say by which day the office finds what stands in the way. The day alone: what it is about may tell something about health. */
interface TellsItsDay extends ErasureBlocker
{
    /** Null: it has no day, such as a place in a line. Asked only for somebody this blocker stops. */
    public function day(string $personId): ?CarbonImmutable;
}
