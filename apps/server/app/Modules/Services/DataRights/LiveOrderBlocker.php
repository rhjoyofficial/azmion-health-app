<?php

declare(strict_types=1);

namespace App\Modules\Services\DataRights;

use App\Core\DataRights\ErasureBlocker;

/**
 * Nobody is deleted while a partner is on the way to them or a report is still to come: the order ends first, and one that nobody pays ends
 * by itself. It is asked under the lock on the person that PlaceLabOrder takes too, so of an order and an accept one always sees the other.
 */
final readonly class LiveOrderBlocker implements ErasureBlocker
{
    public function __construct(private LiveOrders $live) {}

    public function blocks(string $personId): ?string
    {
        return $this->live->hasAny($personId) ? LiveOrders::WORD : null;
    }
}
