<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use Carbon\CarbonImmutable;

/** The hours of a duty shift that is closed (plan-WP-13 decision 51). The Doctors module binds it; it owns the roster. */
interface DutyHours
{
    /**
     * Shifts that ended after this moment and are closed, in the order of their ids.
     *
     * @return list<string> shift ids
     */
    public function closedSince(CarbonImmutable $since, int $limit, ?string $after = null): array;

    /** Null: no such shift, or it is not closed. */
    public function of(string $shiftId): ?ClosedShift;
}
