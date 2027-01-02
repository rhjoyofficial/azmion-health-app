<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Contracts;

/**
 * What this module asks about the call itself (WP-16 owns the answers). Everything else about a consult stands in its row.
 */
interface CallFacts
{
    /** Seconds in which both pictures were seen, counted by the server; never the kind of call that was booked (RT-32). */
    public function videoSeconds(string $consultId): int;

    /**
     * The points of the checklist that nobody has ticked and nobody has said do not apply.
     *
     * @return list<string>
     */
    public function openPoints(string $consultId): array;
}
